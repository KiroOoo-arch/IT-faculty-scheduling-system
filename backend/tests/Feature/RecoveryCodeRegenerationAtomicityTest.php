<?php

namespace Tests\Feature;

use App\Models\MfaRecoveryCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\TestCase;

/**
 * Recovery-code regeneration is one unit of work.
 *
 * The original implementation deleted the account's existing codes and then
 * inserted the replacements as two independent statements. If the insert failed
 * — a deadlock, a dropped connection, a full disk — the delete had already
 * committed, so an account with MFA enabled was left with no recovery codes and
 * no way to obtain new ones without a working authenticator. These tests pin the
 * delete and the insert to a single transaction and prove that a failed
 * replacement leaves the previous set intact.
 */
class RecoveryCodeRegenerationAtomicityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $password = 'password';

    // secret-scan:allow-next — synthetic RFC 4648 Base32 TOTP secret fixture for recovery-code atomicity tests
    private string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    /** @var array<int, string> the ten hashes that existed before regeneration */
    private array $originalHashes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt($this->password),
            'role' => 'admin',
        ]);

        $this->admin->forceFill([
            'mfa_secret' => Crypt::encryptString($this->secret),
            'mfa_enabled_at' => now(),
        ])->save();

        foreach (range(1, 10) as $index) {
            $this->originalHashes[] = MfaRecoveryCode::create([
                'user_id' => $this->admin->id,
                'code_hash' => Hash::make("OLD{$index}-CODE"),
            ])->code_hash;
        }
    }

    private function currentCode(): string
    {
        return (new Google2FA())->getCurrentOtp($this->secret);
    }

    /** Fail the write that replaces the codes, and only that write. */
    private function failRecoveryCodeInsert(): void
    {
        DB::listen(function ($query): void {
            $sql = strtolower($query->sql);

            if (str_starts_with($sql, 'insert into') && str_contains($sql, 'mfa_recovery_codes')) {
                throw new RuntimeException('forced recovery-code insert failure');
            }
        });
    }

    #[Test]
    public function a_failure_during_replacement_preserves_the_original_codes(): void
    {
        $this->failRecoveryCodeInsert();

        $this->actingAs($this->admin)
            ->postJson('/api/mfa/recovery-codes/regenerate', [
                'password' => $this->password,
                'code' => $this->currentCode(),
            ])
            ->assertStatus(500);

        // All ten original codes survive, and none of them was consumed.
        $this->assertSame(10, MfaRecoveryCode::where('user_id', $this->admin->id)->count());
        $this->assertSame(10, MfaRecoveryCode::where('user_id', $this->admin->id)->whereNull('used_at')->count());

        $stored = MfaRecoveryCode::where('user_id', $this->admin->id)->pluck('code_hash')->all();

        foreach ($this->originalHashes as $hash) {
            $this->assertContains($hash, $stored, 'The transaction must restore every original recovery code.');
        }
    }

    #[Test]
    public function a_successful_regeneration_replaces_exactly_ten_codes(): void
    {
        $response = $this->actingAs($this->admin)
            ->postJson('/api/mfa/recovery-codes/regenerate', [
                'password' => $this->password,
                'code' => $this->currentCode(),
            ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Recovery codes regenerated.')
            ->assertJsonStructure(['message', 'recovery_codes']);

        $plaintext = $response->json('recovery_codes');
        $this->assertCount(10, $plaintext);

        // Exactly ten rows, all unused, and none of them is an old code.
        $rows = MfaRecoveryCode::where('user_id', $this->admin->id)->get();
        $this->assertCount(10, $rows);
        $this->assertSame(10, $rows->whereNull('used_at')->count());

        foreach ($this->originalHashes as $hash) {
            $this->assertNotContains($hash, $rows->pluck('code_hash')->all());
        }

        // Each plaintext code exists only in this response: at rest it is hashed.
        foreach ($plaintext as $code) {
            $this->assertTrue(
                $rows->contains(fn (MfaRecoveryCode $row): bool => Hash::check($code, $row->code_hash)),
                'Every returned code must verify against exactly one stored hash.'
            );
            $this->assertStringNotContainsString($code, $rows->pluck('code_hash')->implode(' '));
        }
    }

    #[Test]
    public function regeneration_requires_the_current_password_and_a_valid_code(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/mfa/recovery-codes/regenerate', [
                'password' => 'not-the-password',
                'code' => $this->currentCode(),
            ])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Incorrect password.');

        $this->actingAs($this->admin)
            ->postJson('/api/mfa/recovery-codes/regenerate', [
                'password' => $this->password,
                'code' => '000000',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Invalid authenticator code.');

        // A refused attempt never touches the existing codes.
        $this->assertSame(10, MfaRecoveryCode::where('user_id', $this->admin->id)->count());
    }

    #[Test]
    public function no_plaintext_recovery_code_is_written_to_the_application_log(): void
    {
        $response = $this->actingAs($this->admin)
            ->postJson('/api/mfa/recovery-codes/regenerate', [
                'password' => $this->password,
                'code' => $this->currentCode(),
            ])
            ->assertOk();

        $logPath = storage_path('logs/laravel.log');
        $log = is_file($logPath) ? (string) file_get_contents($logPath) : '';

        foreach ($response->json('recovery_codes') as $code) {
            $this->assertStringNotContainsString($code, $log);
        }
    }
}
