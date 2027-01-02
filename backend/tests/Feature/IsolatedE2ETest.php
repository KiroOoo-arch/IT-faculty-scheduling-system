<?php

namespace Tests\Feature;

use App\Models\Faculty;
use App\Models\Room;
use App\Models\Schedule;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\EnrollsMfa;
use Tests\TestCase;

/**
 * Isolated Laravel workflow integration test.
 *
 * Verifies the Laravel scheduling workflow end-to-end against the disposable
 * PostgreSQL database (`scheduling_system_testing_isolated`), including:
 *   - database connection isolation,
 *   - mandatory admin MFA authentication (both restricted token enforcement for
 *     unenrolled admins and MFA challenge + TOTP verification for enrolled
 *     admins),
 *   - schedule generation, approval, publication, unpublish, rejection,
 *     conflict handling, and session updates.
 *
 * Uses Http::fake() to mock AI-engine requests; NOT a live AI-engine E2E test.
 */
class IsolatedE2ETest extends TestCase
{
    use DatabaseTransactions;
    use EnrollsMfa;

    // secret-scan:allow-next — synthetic RFC 4648 Base32 TOTP secret fixture for automated MFA tests
    private const TEST_TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private User $admin;
    private Section $section;
    private Faculty $faculty;
    private Subject $subject;
    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'scheduling.ai_engine.url' => 'http://127.0.0.1:8001',
            'scheduling.ai_engine.token' => 'phpunit-isolated-e2e-engine-token',
        ]);

        // Set up an MFA-enrolled admin user for authentication.
        // DatabaseTransactions wraps each test in a transaction that rolls back
        // after the test method completes.
        $this->admin = User::firstOrCreate(
            ['email' => 'admin@scheduling.test'],
            [
                'name' => 'Department Head',
                'password' => Hash::make('secret'),
                'role' => 'admin',
            ],
        );

        $this->admin->forceFill([
            'name' => 'Department Head',
            'password' => Hash::make('secret'),
            'role' => 'admin',
            'mfa_last_totp_step' => null,
        ])->save();
        $this->enrollInMfa($this->admin, self::TEST_TOTP_SECRET);

        // Set up a section for testing
        $this->section = Section::create([
            'name' => 'BSIT 3A',
            'year_level' => 3,
            'semester_name' => 'Fall',
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '08:00:00',
            'preferred_end_time' => '17:00:00',
            'academic_year' => '2026-2027',
        ]);

        // Set up a faculty
        $this->faculty = Faculty::create([
            'name' => 'Dr. Test Faculty',
            'faculty_type' => 'full_time',
            'max_teaching_load' => 24,
            'is_active' => true,
        ]);

        // Set up a minor/shared subject with 2 lecture hours and 0 lab hours so
        // a single 08:00–10:00 lecture session satisfies publication completeness.
        $this->subject = Subject::create([
            'code' => 'CPTR3',
            'title' => 'Computer Programming',
            'year_level' => 3,
            'semester_name' => 'Fall',
            'lecture_hours' => 2,
            'lab_hours' => 0,
            'classification' => Subject::CLASSIFICATION_MINOR,
        ]);

        // Set up a room
        $this->room = Room::create([
            'name' => 'Room A-101',
            'type' => 'lecture',
            'capacity' => 50,
            'status' => 'available',
        ]);

        // Assign subject to faculty and section
        $this->faculty->subjects()->attach($this->subject->id);
        $this->section->subjects()->attach($this->subject->id);
    }

    /**
     * Authenticate the MFA-enrolled admin through the real two-step flow:
     *   1. POST /api/login -> 200 { mfa_required: true, challenge } (no token)
     *   2. POST /api/mfa/verify -> 200 { token, user }
     */
    private function authenticateAdminWithMfa(): string
    {
        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@scheduling.test',
            'password' => 'secret',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonPath('mfa_required', true)
            ->assertJsonMissingPath('token');

        $challenge = (string) $loginResponse->json('challenge');
        $this->assertNotSame('', $challenge, 'Enrolled admin login must return an MFA challenge.');

        $code = (new Google2FA())->getCurrentOtp(self::TEST_TOTP_SECRET);

        $verifyResponse = $this->postJson('/api/mfa/verify', [
            'challenge' => $challenge,
            'code' => $code,
        ]);

        $verifyResponse->assertStatus(200);
        $token = (string) $verifyResponse->json('token');
        $this->assertNotSame('', $token, 'MFA verification must return a bearer token.');

        $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ]);

        return $token;
    }

    /**
     * Fake a valid OPTIMAL AI-engine response covering the fixture's 2-hour
     * lecture subject using canonical HH:MM wall-clock times.
     */
    private function fakeOptimalScheduleGeneration(): void
    {
        Http::fake([
            '127.0.0.1:8001/generate-schedule/*' => Http::response([
                'status' => 'OPTIMAL',
                'message' => null,
                'sessions' => [
                    [
                        'subject_id' => $this->subject->id,
                        'faculty_id' => $this->faculty->id,
                        'room_id' => $this->room->id,
                        'session_type' => 'lecture',
                        'day_of_week' => 1,
                        'start_time' => '08:00',
                        'end_time' => '10:00',
                        'start_hour' => 8,
                        'end_hour' => 10,
                        'is_scheduled' => true,
                    ],
                ],
            ], 200),
        ]);
    }

    /** Test: Verifies Laravel database connection isolation */
    public function test_laravel_connection_isolation(): void
    {
        $dbName = DB::connection()->getDatabaseName();
        $sqlName = DB::select('SELECT current_database()')[0]->current_database;

        $this->assertEquals(
            'scheduling_system_testing_isolated',
            $dbName,
            'Database connection should use the isolated test database'
        );
        $this->assertEquals(
            'scheduling_system_testing_isolated',
            $sqlName,
            'SQL current_database() should return the isolated test database'
        );
    }

    /** Test: Unenrolled admin receives a restricted token and is denied business routes */
    public function test_unenrolled_admin_receives_restricted_token_and_is_blocked_from_business_routes(): void
    {
        $unenrolled = User::create([
            'name' => 'Unenrolled Admin',
            'email' => 'unenrolled-admin@scheduling.test',
            'password' => Hash::make('secret'),
            'role' => 'admin',
        ]);

        $loginResponse = $this->postJson('/api/login', [
            'email' => $unenrolled->email,
            'password' => 'secret',
        ]);

        $loginResponse->assertStatus(200)
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('mfa_enrolled', false)
            ->assertJsonPath('restricted', true);

        $restrictedToken = (string) $loginResponse->json('token');
        $this->assertNotSame('', $restrictedToken);

        $this->withHeaders(['Authorization' => 'Bearer ' . $restrictedToken])
            ->getJson('/api/schedules')
            ->assertStatus(403)
            ->assertJsonPath('mfa_enrolled', false);
    }

    /** Test: Admin MFA authentication and schedule generation */
    public function test_admin_can_generate_schedule(): void
    {
        $this->authenticateAdminWithMfa();
        $this->fakeOptimalScheduleGeneration();

        $response = $this->postJson("/api/schedules/generate/{$this->section->id}", []);

        $response->assertStatus(200);
        $data = $response->json();

        // ScheduleController@generate answers {schedule_id, status, sessions, unscheduled};
        // the persisted schedule's own status is 'draft' even when the engine reports OPTIMAL.
        $this->assertArrayHasKey('schedule_id', $data);
        $schedule = Schedule::find($data['schedule_id']);
        $this->assertNotNull($schedule);
        $this->assertEquals('draft', $schedule->status);
    }

    /** Test: Schedule retrieval and status validation */
    public function test_schedule_retrieval_and_status(): void
    {
        $this->authenticateAdminWithMfa();
        $this->fakeOptimalScheduleGeneration();

        $scheduleId = $this->postJson("/api/schedules/generate/{$this->section->id}", [])
            ->assertStatus(200)
            ->json('schedule_id');
        $this->assertNotNull($scheduleId, 'Schedule should be created');

        $response = $this->getJson('/api/schedules');
        $response->assertStatus(200);
        $this->assertGreaterThan(0, count($response->json()));

        $scheduleResponse = $this->getJson("/api/schedules/{$scheduleId}");
        $scheduleResponse->assertStatus(200);
    }

    /** Test: Schedule approval */
    public function test_schedule_approval(): void
    {
        $this->authenticateAdminWithMfa();
        $this->fakeOptimalScheduleGeneration();

        $scheduleId = $this->postJson("/api/schedules/generate/{$this->section->id}", [])
            ->assertStatus(200)
            ->json('schedule_id');
        $this->assertNotNull($scheduleId, 'Schedule should be created');

        $approveResponse = $this->patchJson("/api/schedules/{$scheduleId}/approve", []);
        $approveResponse->assertStatus(200);

        $updatedResponse = $this->getJson("/api/schedules/{$scheduleId}");
        $updatedResponse->assertStatus(200);
        $this->assertEquals('approved', $updatedResponse->json()['status'] ?? null);
    }

    /** Test: Schedule publication */
    public function test_schedule_publication(): void
    {
        $this->authenticateAdminWithMfa();
        $this->fakeOptimalScheduleGeneration();

        $scheduleId = $this->postJson("/api/schedules/generate/{$this->section->id}", [])
            ->assertStatus(200)
            ->json('schedule_id');
        $this->assertNotNull($scheduleId, 'Schedule should be created');

        $this->patchJson("/api/schedules/{$scheduleId}/approve", [])->assertStatus(200);

        $publishResponse = $this->patchJson("/api/schedules/{$scheduleId}/publish", []);
        $publishResponse->assertStatus(200);

        $updatedResponse = $this->getJson("/api/schedules/{$scheduleId}");
        $updatedResponse->assertStatus(200);
        $this->assertEquals('published', $updatedResponse->json()['status'] ?? null);
    }

    /** Test: Schedule unpublish */
    public function test_schedule_unpublish(): void
    {
        $this->authenticateAdminWithMfa();
        $this->fakeOptimalScheduleGeneration();

        $scheduleId = $this->postJson("/api/schedules/generate/{$this->section->id}", [])
            ->assertStatus(200)
            ->json('schedule_id');
        $this->assertNotNull($scheduleId, 'Schedule should be created');

        $this->patchJson("/api/schedules/{$scheduleId}/approve", [])->assertStatus(200);
        $this->patchJson("/api/schedules/{$scheduleId}/publish", [])->assertStatus(200);
        $this->patchJson("/api/schedules/{$scheduleId}/unpublish", [])->assertStatus(200);

        $response = $this->getJson("/api/schedules/{$scheduleId}");
        $response->assertStatus(200);
        $this->assertEquals('draft', $response->json()['status'] ?? null);
    }

    /** Test: Schedule rejection */
    public function test_schedule_rejection(): void
    {
        $this->authenticateAdminWithMfa();
        $this->fakeOptimalScheduleGeneration();

        $scheduleId = $this->postJson("/api/schedules/generate/{$this->section->id}", [])
            ->assertStatus(200)
            ->json('schedule_id');
        $this->assertNotNull($scheduleId, 'Schedule should be created');

        $rejectResponse = $this->patchJson("/api/schedules/{$scheduleId}/reject", []);
        $rejectResponse->assertStatus(200);

        $updatedResponse = $this->getJson("/api/schedules/{$scheduleId}");
        $updatedResponse->assertStatus(200);
        $this->assertEquals('rejected', $updatedResponse->json()['status'] ?? null);
    }

    /** Test: Conflict / infeasible validation */
    public function test_conflict_validation(): void
    {
        $this->authenticateAdminWithMfa();

        Http::fake([
            '127.0.0.1:8001/generate-schedule/*' => Http::response([
                'status' => 'INFEASIBLE',
                'message' => 'Room booking conflict detected.',
                'sessions' => [],
            ], 200),
        ]);

        // A non-feasible engine result is answered 422 with the engine's
        // diagnostic message and writes no draft.
        $response = $this->postJson("/api/schedules/generate/{$this->section->id}", []);
        $response->assertStatus(422);
        $this->assertStringContainsString(
            'Room booking conflict detected.',
            (string) $response->json('message')
        );

        $conflictResponse = $this->getJson('/api/reports/conflicts');
        $conflictResponse->assertStatus(200);
    }

    /** Test: Session management */
    public function test_session_management(): void
    {
        $this->authenticateAdminWithMfa();
        $this->fakeOptimalScheduleGeneration();

        $scheduleId = $this->postJson("/api/schedules/generate/{$this->section->id}", [])
            ->assertStatus(200)
            ->json('schedule_id');
        $this->assertNotNull($scheduleId, 'Schedule should be created');

        $sessionsResponse = $this->getJson("/api/schedules/{$scheduleId}/sessions");
        $sessionsResponse->assertStatus(200);
        $sessions = $sessionsResponse->json('sessions');
        $this->assertGreaterThan(0, count($sessions));

        $updateResponse = $this->putJson("/api/schedules/{$scheduleId}/sessions", [
            'sessions' => [
                ['id' => $sessions[0]['id'], 'start_time' => '08:00', 'end_time' => '09:00'],
            ],
        ]);
        $updateResponse->assertStatus(200);
    }

    /** Test: Verifies the workflow ends with proper final retrieval */
    public function test_workflow_final_retrieval(): void
    {
        $this->authenticateAdminWithMfa();
        $this->fakeOptimalScheduleGeneration();

        $scheduleId = $this->postJson("/api/schedules/generate/{$this->section->id}", [])
            ->assertStatus(200)
            ->json('schedule_id');
        $this->assertNotNull($scheduleId);

        $this->patchJson("/api/schedules/{$scheduleId}/approve", [])->assertStatus(200);
        $this->patchJson("/api/schedules/{$scheduleId}/publish", [])->assertStatus(200);

        $finalResponse = $this->getJson("/api/schedules/{$scheduleId}");
        $finalResponse->assertStatus(200);
        $this->assertEquals('published', $finalResponse->json()['status'] ?? null);
    }
}
