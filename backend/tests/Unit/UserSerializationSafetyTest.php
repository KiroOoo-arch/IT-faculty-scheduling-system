<?php

namespace Tests\Unit;

use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Defense-in-depth serialization test verifying that `User` never exposes
 * `password`, `remember_token`, or `mfa_secret` in array or JSON payloads.
 *
 * Extends `Tests\TestCase` (with no database traits or queries) so Laravel's
 * facade root is initialized when Eloquent executes the `password => 'hashed'`
 * cast on `User`.
 */
class UserSerializationSafetyTest extends TestCase
{
    #[Test]
    public function it_hides_password_remember_token_and_mfa_secret_on_serialization(): void
    {
        $user = new User();
        $user->forceFill([
            'id' => 1,
            'name' => 'Demo Admin',
            'email' => 'admin@example.com',
            'role' => 'admin',
            'password' => 'hashed-password-placeholder',
            'remember_token' => 'remember-token-placeholder',
            'mfa_secret' => 'encrypted-mfa-secret-placeholder',
            'mfa_last_totp_step' => 59999999,
        ]);

        $rawAttributes = $user->getAttributes();
        $storedPasswordHash = (string) ($rawAttributes['password'] ?? '');

        $this->assertNotSame('', $storedPasswordHash);
        $this->assertNotSame('hashed-password-placeholder', $storedPasswordHash);
        $this->assertSame('encrypted-mfa-secret-placeholder', $rawAttributes['mfa_secret'] ?? null);
        $this->assertSame(59999999, $rawAttributes['mfa_last_totp_step'] ?? null);

        $asArray = $user->toArray();
        $asJson = $user->toJson();

        $this->assertArrayHasKey('id', $asArray);
        $this->assertArrayHasKey('name', $asArray);
        $this->assertArrayHasKey('email', $asArray);
        $this->assertArrayHasKey('role', $asArray);

        $this->assertArrayNotHasKey('password', $asArray);
        $this->assertArrayNotHasKey('remember_token', $asArray);
        $this->assertArrayNotHasKey('mfa_secret', $asArray);
        $this->assertArrayNotHasKey('mfa_last_totp_step', $asArray);

        $this->assertStringNotContainsString('hashed-password-placeholder', $asJson);
        $this->assertStringNotContainsString($storedPasswordHash, $asJson);
        $this->assertStringNotContainsString('remember-token-placeholder', $asJson);
        $this->assertStringNotContainsString('encrypted-mfa-secret-placeholder', $asJson);
        $this->assertStringNotContainsString('59999999', $asJson);
    }
}
