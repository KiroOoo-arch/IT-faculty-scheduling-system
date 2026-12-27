<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * D-04 — Sanctum logout token revocation tests.
 *
 * Verifies that POST /api/logout revokes only the currently authenticated
 * personal access token, preserves other tokens belonging to the same user or
 * other users, rejects unauthenticated requests via auth:sanctum, handles
 * transient/missing access tokens safely, and does not leak token material.
 */
class AuthLogoutTokenRevocationTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(string $email): User
    {
        return User::create([
            'name' => 'Department Head',
            'email' => $email,
            'password' => Hash::make('Unique-Test-Credential-2026!'),
            'role' => 'admin',
        ]);
    }

    #[Test]
    public function logout_revokes_only_the_authenticated_users_current_access_token(): void
    {
        $admin = $this->createAdmin('admin-logout-a@test.local');

        $currentToken = $admin->createToken('current-device');
        $otherToken = $admin->createToken('other-device');

        $response = $this->withHeader('Authorization', 'Bearer '.$currentToken->plainTextToken)
            ->postJson('/api/logout');

        $response->assertOk()
            ->assertExactJson(['message' => 'Logged out successfully']);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $currentToken->accessToken->id,
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $otherToken->accessToken->id,
        ]);

        // Clear cached Sanctum guard user so subsequent requests resolve bearer tokens fresh.
        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$currentToken->plainTextToken)
            ->getJson('/api/me')
            ->assertUnauthorized();

        // Re-submitting logout with the already-revoked token must also fail with 401.
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$currentToken->plainTextToken)
            ->postJson('/api/logout')
            ->assertUnauthorized();

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$otherToken->plainTextToken)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('email', $admin->email);
    }

    #[Test]
    public function logout_does_not_revoke_another_users_access_tokens(): void
    {
        $adminA = $this->createAdmin('admin-a@test.local');
        $adminB = $this->createAdmin('admin-b@test.local');

        $tokenA = $adminA->createToken('admin-a-token');
        $tokenB = $adminB->createToken('admin-b-token');

        $this->withHeader('Authorization', 'Bearer '.$tokenA->plainTextToken)
            ->postJson('/api/logout')
            ->assertOk()
            ->assertExactJson(['message' => 'Logged out successfully']);

        $this->assertDatabaseMissing('personal_access_tokens', [
            'id' => $tokenA->accessToken->id,
        ]);
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $tokenB->accessToken->id,
        ]);

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$tokenB->plainTextToken)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $adminB->id);
    }

    #[Test]
    public function unauthenticated_logout_request_is_rejected_with_401(): void
    {
        $this->postJson('/api/logout')
            ->assertUnauthorized();

        // Non-JSON API request still renders JSON 401 via bootstrap shouldRenderJsonWhen.
        $this->post('/api/logout')
            ->assertUnauthorized();

        $this->withHeader('Authorization', 'Bearer invalid-nonexistent-token')
            ->postJson('/api/logout')
            ->assertUnauthorized();
    }

    #[Test]
    public function logout_handles_transient_or_missing_current_access_token_safely(): void
    {
        $admin = $this->createAdmin('admin-transient@test.local');
        $persistedToken = $admin->createToken('existing-device');

        // Sanctum::actingAs attaches a TransientToken (no delete() method).
        Sanctum::actingAs($admin);

        $this->postJson('/api/logout')
            ->assertOk()
            ->assertExactJson(['message' => 'Logged out successfully']);

        // Plain actingAs on sanctum guard leaves currentAccessToken() as null.
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'sanctum');

        $this->postJson('/api/logout')
            ->assertOk()
            ->assertExactJson(['message' => 'Logged out successfully']);

        // Unrelated persisted token must remain intact when no PersonalAccessToken was presented.
        $this->assertNotNull(PersonalAccessToken::find($persistedToken->accessToken->id));
    }

    #[Test]
    public function logout_response_does_not_expose_token_or_internal_details(): void
    {
        $admin = $this->createAdmin('admin-leak-check@test.local');
        $token = $admin->createToken('leak-check-token');

        $response = $this->withHeader('Authorization', 'Bearer '.$token->plainTextToken)
            ->postJson('/api/logout');

        $response->assertOk()
            ->assertExactJson(['message' => 'Logged out successfully']);

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString($token->plainTextToken, $body);
        $this->assertStringNotContainsString($token->accessToken->token, $body);
    }
}
