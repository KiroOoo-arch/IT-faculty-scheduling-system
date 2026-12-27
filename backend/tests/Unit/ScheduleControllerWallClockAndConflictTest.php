<?php

namespace Tests\Unit;

use App\Http\Controllers\ScheduleController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use stdClass;

/**
 * D-05: pure database-free unit tests for ScheduleController's canonical
 * wall-clock HH:MM validation (00:00–23:59), batch-response validation
 * consistency with single-section validation, and generated conflict-message
 * spacing/formatting.
 *
 * Uses no Laravel bootstrap, no `.env`, and no database connection.
 */
class ScheduleControllerWallClockAndConflictTest extends TestCase
{
    private ScheduleController $controller;
    private ReflectionMethod $isValidWallClockTime;
    private ReflectionMethod $batchResponseIsValid;
    private ReflectionMethod $engineResponseIsValid;
    private ReflectionMethod $detectGeneratedConflicts;

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new ReflectionClass(ScheduleController::class);
        $this->controller = $reflection->newInstanceWithoutConstructor();
        $this->isValidWallClockTime = $reflection->getMethod('isValidWallClockTime');
        $this->batchResponseIsValid = $reflection->getMethod('batchResponseIsValid');
        $this->engineResponseIsValid = $reflection->getMethod('engineResponseIsValid');
        $this->detectGeneratedConflicts = $reflection->getMethod('detectGeneratedConflicts');
    }

    /**
     * Build a valid batch response fixture with optional session overrides.
     *
     * @param  array<string, mixed>  $sessionOverrides
     * @param  list<string>  $unsetKeys
     * @return array<string, mixed>
     */
    private function makeBatchResponse(array $sessionOverrides = [], array $unsetKeys = []): array
    {
        $session = array_merge([
            'subject_id' => 10,
            'faculty_id' => 20,
            'room_id' => 30,
            'session_type' => 'lecture',
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
        ], $sessionOverrides);

        foreach ($unsetKeys as $key) {
            unset($session[$key]);
        }

        return [
            'ok' => true,
            'term' => [
                'academic_year' => '2026-2027',
                'semester_name' => '1st Semester',
            ],
            'sections' => [
                [
                    'section_id' => 11,
                    'status' => 'generated',
                ],
            ],
            'generated' => [
                [
                    'section_id' => 11,
                    'sessions' => [$session],
                ],
            ],
            'preserved' => [],
            'order' => [11],
            'validation' => ['passed' => true],
            'diagnostics' => [],
            'fairness_note' => null,
        ];
    }

    /**
     * Build a valid single-section engine response fixture for cross-checking
     * validator consistency with batchResponseIsValid().
     *
     * @param  array<string, mixed>  $sessionOverrides
     * @param  list<string>  $unsetKeys
     * @return array<string, mixed>
     */
    private function makeSingleEngineResponse(array $sessionOverrides = [], array $unsetKeys = []): array
    {
        $session = array_merge([
            'subject_id' => 10,
            'faculty_id' => 20,
            'room_id' => 30,
            'session_type' => 'lecture',
            'day_of_week' => 1,
            'start_time' => '08:00',
            'end_time' => '10:00',
            'is_scheduled' => true,
        ], $sessionOverrides);

        foreach ($unsetKeys as $key) {
            unset($session[$key]);
        }

        return [
            'status' => 'OPTIMAL',
            'message' => null,
            'sessions' => [$session],
        ];
    }

    /**
     * Build an in-memory sibling live session object matching the property
     * shape consumed by detectGeneratedConflicts().
     */
    private function makeExternalSession(
        int $day,
        string $startTime,
        string $endTime,
        int $facultyId,
        int $roomId,
        ?string $roomName,
        int $scheduleId,
        ?string $sectionName,
    ): object {
        $section = $sectionName === null ? null : (object) ['name' => $sectionName];
        $schedule = (object) ['section' => $section];
        $room = (object) ['name' => $roomName];

        return (object) [
            'day_of_week' => $day,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'faculty_id' => $facultyId,
            'room_id' => $roomId,
            'room' => $room,
            'schedule_id' => $scheduleId,
            'schedule' => $schedule,
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validWallClockTimes(): array
    {
        return [
            'lower boundary midnight' => ['00:00'],
            'early morning upper minute' => ['00:59'],
            'normal morning time' => ['08:00'],
            'midday half-hour' => ['12:30'],
            'evening hour rollover' => ['19:59'],
            'twenty-hour lower boundary' => ['20:00'],
            'upper boundary before midnight' => ['23:59'],
        ];
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidWallClockTimes(): array
    {
        return [
            'invalid hour 24:00' => ['24:00'],
            'invalid hour 24:01' => ['24:01'],
            'invalid hour and minute 25:99' => ['25:99'],
            'invalid hour 99:00' => ['99:00'],
            'invalid minute 00:60' => ['00:60'],
            'invalid minute 12:60' => ['12:60'],
            'invalid minute 23:60' => ['23:60'],
            'invalid minute 12:99' => ['12:99'],
            'empty string' => [''],
            'single digit hour' => ['8:00'],
            'single digit minute' => ['08:0'],
            'includes seconds' => ['08:00:00'],
            'leading whitespace' => [' 08:00'],
            'trailing whitespace' => ['08:00 '],
            'trailing LF newline' => ["08:00\n"],
            'trailing CRLF newline' => ["08:00\r\n"],
            'trailing CR' => ["08:00\r"],
            'non-numeric characters' => ['ab:cd'],
            'wrong separator' => ['08-00'],
            'missing separator' => ['0800'],
            'negative hour' => ['-01:00'],
            'null value' => [null],
            'integer value' => [800],
            'zero integer' => [0],
            'float value' => [8.5],
            'boolean true' => [true],
            'boolean false' => [false],
            'array value' => [['08:00']],
            'object value' => [new stdClass()],
        ];
    }

    #[DataProvider('validWallClockTimes')]
    public function test_is_valid_wall_clock_time_accepts_canonical_values(string $time): void
    {
        $this->assertTrue($this->isValidWallClockTime->invoke($this->controller, $time));
    }

    #[DataProvider('invalidWallClockTimes')]
    public function test_is_valid_wall_clock_time_rejects_invalid_malformed_and_non_string_values(mixed $value): void
    {
        $this->assertFalse($this->isValidWallClockTime->invoke($this->controller, $value));
    }

    #[DataProvider('validWallClockTimes')]
    public function test_batch_and_single_response_validators_accept_valid_wall_clock_times(string $time): void
    {
        $batchStart = $this->makeBatchResponse(['start_time' => $time, 'end_time' => '23:59']);
        $batchEnd = $this->makeBatchResponse(['start_time' => '00:00', 'end_time' => $time]);
        $singleStart = $this->makeSingleEngineResponse(['start_time' => $time, 'end_time' => '23:59']);
        $singleEnd = $this->makeSingleEngineResponse(['start_time' => '00:00', 'end_time' => $time]);

        $this->assertTrue($this->batchResponseIsValid->invoke($this->controller, $batchStart, '2026-2027', '1st Semester', [11]));
        $this->assertTrue($this->batchResponseIsValid->invoke($this->controller, $batchEnd, '2026-2027', '1st Semester', [11]));
        $this->assertTrue($this->engineResponseIsValid->invoke($this->controller, $singleStart));
        $this->assertTrue($this->engineResponseIsValid->invoke($this->controller, $singleEnd));
    }

    #[DataProvider('invalidWallClockTimes')]
    public function test_batch_response_validation_rejects_invalid_start_and_end_wall_clock_times(mixed $badTime): void
    {
        $badStartBatch = $this->makeBatchResponse(['start_time' => $badTime]);
        $badEndBatch = $this->makeBatchResponse(['end_time' => $badTime]);
        $badStartSingle = $this->makeSingleEngineResponse(['start_time' => $badTime]);
        $badEndSingle = $this->makeSingleEngineResponse(['end_time' => $badTime]);

        $this->assertFalse($this->batchResponseIsValid->invoke($this->controller, $badStartBatch, '2026-2027', '1st Semester', [11]));
        $this->assertFalse($this->batchResponseIsValid->invoke($this->controller, $badEndBatch, '2026-2027', '1st Semester', [11]));
        $this->assertFalse($this->engineResponseIsValid->invoke($this->controller, $badStartSingle));
        $this->assertFalse($this->engineResponseIsValid->invoke($this->controller, $badEndSingle));
    }

    public function test_batch_response_validation_rejects_missing_start_or_end_time_keys(): void
    {
        $missingStart = $this->makeBatchResponse([], ['start_time']);
        $missingEnd = $this->makeBatchResponse([], ['end_time']);
        $missingStartSingle = $this->makeSingleEngineResponse([], ['start_time']);
        $missingEndSingle = $this->makeSingleEngineResponse([], ['end_time']);

        $this->assertFalse($this->batchResponseIsValid->invoke($this->controller, $missingStart, '2026-2027', '1st Semester', [11]));
        $this->assertFalse($this->batchResponseIsValid->invoke($this->controller, $missingEnd, '2026-2027', '1st Semester', [11]));
        $this->assertFalse($this->engineResponseIsValid->invoke($this->controller, $missingStartSingle));
        $this->assertFalse($this->engineResponseIsValid->invoke($this->controller, $missingEndSingle));
    }

    public function test_batch_response_validation_rejects_invalid_time_in_subsequent_session_or_section(): void
    {
        $secondSessionInvalid = $this->makeBatchResponse();
        $secondSessionInvalid['generated'][0]['sessions'][] = [
            'subject_id' => 11,
            'faculty_id' => 20,
            'room_id' => 30,
            'session_type' => 'laboratory',
            'day_of_week' => 2,
            'start_time' => '12:60',
            'end_time' => '14:00',
        ];

        $this->assertFalse($this->batchResponseIsValid->invoke(
            $this->controller,
            $secondSessionInvalid,
            '2026-2027',
            '1st Semester',
            [11],
        ));

        $secondSectionInvalid = $this->makeBatchResponse();
        $secondSectionInvalid['sections'][] = ['section_id' => 12, 'status' => 'generated'];
        $secondSectionInvalid['order'] = [11, 12];
        $secondSectionInvalid['generated'][] = [
            'section_id' => 12,
            'sessions' => [
                [
                    'subject_id' => 10,
                    'faculty_id' => 21,
                    'room_id' => 31,
                    'session_type' => 'lecture',
                    'day_of_week' => 3,
                    'start_time' => '08:00',
                    'end_time' => '25:99',
                ],
            ],
        ];

        $this->assertFalse($this->batchResponseIsValid->invoke(
            $this->controller,
            $secondSectionInvalid,
            '2026-2027',
            '1st Semester',
            [11, 12],
        ));
    }

    public function test_faculty_conflict_message_has_space_before_in_section_and_preserves_formatting(): void
    {
        $scheduled = [
            [
                'faculty_id' => 20,
                'room_id' => 99,
                'day_of_week' => 1,
                'start_time' => '09:00',
                'end_time' => '11:00',
            ],
        ];

        $external = [
            $this->makeExternalSession(
                day: 1,
                startTime: '08:00:00',
                endTime: '10:00:00',
                facultyId: 20,
                roomId: 30,
                roomName: 'Room 101',
                scheduleId: 42,
                sectionName: 'BSIT-1A',
            ),
        ];

        $conflicts = $this->detectGeneratedConflicts->invoke($this->controller, $scheduled, $external);

        $this->assertSame([
            'Faculty is already teaching day 1 8:00 AM–10:00 AM in section BSIT-1A (schedule #42).',
        ], $conflicts);
        $this->assertStringContainsString('8:00 AM–10:00 AM in section BSIT-1A', $conflicts[0]);
        $this->assertStringNotContainsString('AMin section', $conflicts[0]);
    }

    public function test_room_conflict_message_has_space_before_in_section_and_preserves_formatting(): void
    {
        $scheduled = [
            [
                'faculty_id' => 99,
                'room_id' => 30,
                'day_of_week' => 1,
                'start_time' => '09:00',
                'end_time' => '11:00',
            ],
        ];

        $external = [
            $this->makeExternalSession(
                day: 1,
                startTime: '08:00:00',
                endTime: '10:00:00',
                facultyId: 20,
                roomId: 30,
                roomName: 'Lab 101',
                scheduleId: 42,
                sectionName: 'BSIT-1A',
            ),
        ];

        $conflicts = $this->detectGeneratedConflicts->invoke($this->controller, $scheduled, $external);

        $this->assertSame([
            "Room 'Lab 101' is already booked day 1 8:00 AM–10:00 AM in section BSIT-1A (schedule #42).",
        ], $conflicts);
        $this->assertStringContainsString('8:00 AM–10:00 AM in section BSIT-1A', $conflicts[0]);
        $this->assertStringNotContainsString('AMin section', $conflicts[0]);
    }

    public function test_conflict_messages_preserve_pm_half_hour_fallbacks_ordering_and_non_overlap_rules(): void
    {
        $scheduled = [
            // Overlaps both faculty and room on day 3 afternoon
            [
                'faculty_id' => 20,
                'room_id' => 30,
                'day_of_week' => 3,
                'start_time' => '14:00',
                'end_time' => '16:00',
            ],
            // Merely touches 13:30–15:00 at 15:00: must not conflict
            [
                'faculty_id' => 20,
                'room_id' => 30,
                'day_of_week' => 3,
                'start_time' => '15:00',
                'end_time' => '17:00',
            ],
            // Overlaps fallback-named section & room at midnight boundary
            [
                'faculty_id' => 25,
                'room_id' => 35,
                'day_of_week' => 5,
                'start_time' => '00:00',
                'end_time' => '01:00',
            ],
        ];

        $external = [
            $this->makeExternalSession(
                day: 3,
                startTime: '13:30:00',
                endTime: '15:00:00',
                facultyId: 20,
                roomId: 30,
                roomName: 'CL-2',
                scheduleId: 77,
                sectionName: 'BSIT-2B',
            ),
            $this->makeExternalSession(
                day: 5,
                startTime: '00:00:00',
                endTime: '00:30:00',
                facultyId: 25,
                roomId: 35,
                roomName: null,
                scheduleId: 88,
                sectionName: null,
            ),
        ];

        $conflicts = $this->detectGeneratedConflicts->invoke($this->controller, $scheduled, $external);

        $this->assertSame([
            'Faculty is already teaching day 3 1:30 PM–3:00 PM in section BSIT-2B (schedule #77).',
            "Room 'CL-2' is already booked day 3 1:30 PM–3:00 PM in section BSIT-2B (schedule #77).",
            'Faculty is already teaching day 5 12:00 AM–12:30 AM in section schedule #88 (schedule #88).',
            "Room 'room #35' is already booked day 5 12:00 AM–12:30 AM in section schedule #88 (schedule #88).",
        ], $conflicts);

        foreach ($conflicts as $line) {
            $this->assertStringNotContainsString('AMin section', $line);
            $this->assertStringNotContainsString('PMin section', $line);
        }
    }

    public function test_batch_response_validation_rejects_invalid_time_when_ok_is_false_while_allowing_empty_generated(): void
    {
        $validAbort = $this->makeBatchResponse();
        $validAbort['ok'] = false;
        $validAbort['generated'] = [];
        $validAbort['validation'] = ['passed' => false];

        $this->assertTrue($this->batchResponseIsValid->invoke(
            $this->controller,
            $validAbort,
            '2026-2027',
            '1st Semester',
            [11],
        ));

        $corruptedAbort = $this->makeBatchResponse(['start_time' => '25:99']);
        $corruptedAbort['ok'] = false;
        $corruptedAbort['validation'] = ['passed' => false];

        $this->assertFalse($this->batchResponseIsValid->invoke(
            $this->controller,
            $corruptedAbort,
            '2026-2027',
            '1st Semester',
            [11],
        ));
    }

    public function test_conflict_detection_deduplicates_reindexes_and_ignores_different_days(): void
    {
        $scheduled = [
            // First candidate overlaps sibling booking on day 1
            [
                'faculty_id' => 20,
                'room_id' => 30,
                'day_of_week' => 1,
                'start_time' => '08:00',
                'end_time' => '09:00',
            ],
            // Second candidate also overlaps the same sibling booking on day 1 (triggers deduplication)
            [
                'faculty_id' => 20,
                'room_id' => 30,
                'day_of_week' => 1,
                'start_time' => '09:00',
                'end_time' => '10:00',
            ],
            // Same time window on a different day: must produce zero conflicts
            [
                'faculty_id' => 20,
                'room_id' => 30,
                'day_of_week' => 2,
                'start_time' => '08:00',
                'end_time' => '10:00',
            ],
        ];

        $external = [
            $this->makeExternalSession(
                day: 1,
                startTime: '08:00:00',
                endTime: '10:00:00',
                facultyId: 20,
                roomId: 30,
                roomName: 'Room 101',
                scheduleId: 42,
                sectionName: 'BSIT-1A',
            ),
        ];

        $conflicts = $this->detectGeneratedConflicts->invoke($this->controller, $scheduled, $external);

        $this->assertSame([
            0 => 'Faculty is already teaching day 1 8:00 AM–10:00 AM in section BSIT-1A (schedule #42).',
            1 => "Room 'Room 101' is already booked day 1 8:00 AM–10:00 AM in section BSIT-1A (schedule #42).",
        ], $conflicts);

        // Verify pure different-day case yields empty array
        $differentDayOnly = $this->detectGeneratedConflicts->invoke(
            $this->controller,
            [$scheduled[2]],
            $external,
        );
        $this->assertSame([], $differentDayOnly);
    }
}
