<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\EnrollsMfa;
use Tests\TestCase;

/**
 * Targeted tests verifying that `SectionController::store()` resolves BIT and
 * ELEC department IDs dynamically by unique department code rather than
 * hardcoded numeric primary keys 1 and 2, and fails closed if missing.
 */
class SectionDepartmentResolutionTest extends TestCase
{
    use EnrollsMfa;
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return $this->enrollInMfa(User::create([
            'name' => 'Test Admin',
            'email' => 'admin@example.com',
            'password' => Hash::make('TestAdmin#Strong2026!'),
            'role' => 'admin',
        ]));
    }

    /** @return array<string, mixed> */
    private function sectionPayload(string $name): array
    {
        return [
            'name' => $name,
            'year_level' => 1,
            'academic_year' => '2026-2027',
            'semester_name' => '1st Semester',
            'preferred_days' => [1, 2, 3, 4, 5],
            'preferred_start_time' => '07:00',
            'preferred_end_time' => '19:00',
            'student_count' => 40,
        ];
    }

    #[Test]
    public function it_resolves_bit_and_elec_prefixes_using_non_default_department_ids(): void
    {
        // Pre-seed two unrelated departments so BIT and ELEC do NOT get IDs 1 and 2.
        Department::create(['code' => 'LEGACY1', 'name' => 'Legacy Department 1']);
        Department::create(['code' => 'LEGACY2', 'name' => 'Legacy Department 2']);

        $bit = Department::create(['code' => 'BIT', 'name' => 'Industrial Technology']);
        $elec = Department::create(['code' => 'ELEC', 'name' => 'BindTech Electronics']);

        $this->assertGreaterThan(2, $bit->id);
        $this->assertGreaterThan(2, $elec->id);

        $admin = $this->createAdmin();

        $bitResp = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/sections', $this->sectionPayload('BIT-1A'));
        $bitResp->assertStatus(201);
        $this->assertSame($bit->id, (int) $bitResp->json('department_id'));

        $elecResp = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/sections', $this->sectionPayload('ELEC-1AE'));
        $elecResp->assertStatus(201);
        $this->assertSame($elec->id, (int) $elecResp->json('department_id'));
    }

    #[Test]
    public function it_fails_closed_when_inferred_department_code_is_missing(): void
    {
        // Only BIT exists; ELEC is intentionally absent.
        Department::create(['code' => 'BIT', 'name' => 'Industrial Technology']);

        $admin = $this->createAdmin();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/sections', $this->sectionPayload('ELEC-1AE'));

        $response->assertStatus(422);
        $this->assertSame(0, Section::where('name', 'ELEC-1AE')->count());
    }

    #[Test]
    public function it_preserves_null_department_for_non_prefixed_sections(): void
    {
        $admin = $this->createAdmin();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/sections', $this->sectionPayload('GEN-1A'));

        $response->assertStatus(201);
        $this->assertNull($response->json('department_id'));
    }
}
