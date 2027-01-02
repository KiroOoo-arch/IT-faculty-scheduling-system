<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The login endpoint's failure codes.
 *
 * A wrong password is an authentication failure (401), not a malformed request
 * (422). Clients branch on this: 422 sends them looking for a bad field, while
 * 401 is the signal to re-prompt for credentials.
 */
class AuthLoginTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Department Head',
            'email' => 'admin@test.local',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);
    }

    #[Test]
    public function valid_credentials_return_a_token(): void
    {
        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'password',
        ])
            ->assertStatus(200)
            ->assertJsonStructure(['user', 'token']);
    }

    #[Test]
    public function a_wrong_password_is_a_401_not_a_422(): void
    {
        $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'not-the-password',
        ])
            ->assertStatus(401)
            ->assertJsonPath('message', 'The provided credentials are incorrect.');
    }

    #[Test]
    public function an_unknown_email_is_a_401(): void
    {
        $this->postJson('/api/login', [
            'email' => 'nobody@test.local',
            'password' => 'password',
        ])->assertStatus(401);
    }

    #[Test]
    public function an_enrolled_admin_gets_a_challenge_and_no_token(): void
    {
        $this->enroll($this->admin);

        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJsonPath('mfa_required', true)
            ->assertJsonStructure(['challenge', 'expires_in']);

        // A 200 here is not a session: no token is issued until the second
        // factor is presented.
        $this->assertArrayNotHasKey('token', $response->json());
        $this->assertArrayNotHasKey('user', $response->json());
        $this->assertGuest('web');
    }

    #[Test]
    public function an_unenrolled_admin_gets_a_restricted_token_that_admin_routes_refuse(): void
    {
        $response = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('mfa_enrolled', false)
            ->assertJsonPath('restricted', true)
            ->assertJsonStructure(['token', 'user']);

        $token = $response->json('token');

        // The token exists so enrolment can run, but it buys nothing else.
        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/faculties')
            ->assertStatus(403);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/mfa/status')
            ->assertOk()
            ->assertJsonPath('mfa_enabled', false);
    }

    #[Test]
    public function a_non_admin_account_is_refused_with_the_generic_message(): void
    {
        User::create([
            'name' => 'Faculty Record',
            'email' => 'faculty@test.local',
            'password' => bcrypt('password'),
            'role' => 'faculty',
        ]);

        $this->postJson('/api/login', [
            'email' => 'faculty@test.local',
            'password' => 'password',
        ])
            ->assertStatus(401)
            ->assertJsonPath('message', 'The provided credentials are incorrect.');
    }

    private function enroll(User $user): void
    {
        $user->forceFill([
            'mfa_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'),
            'mfa_enabled_at' => now(),
        ])->save();
    }

    #[Test]
    public function a_malformed_request_is_still_a_422(): void
    {
        // Missing fields stay a validation problem, so the two failure modes
        // remain distinguishable from each other.
        $this->postJson('/api/login', [])->assertStatus(422);
    }
}
