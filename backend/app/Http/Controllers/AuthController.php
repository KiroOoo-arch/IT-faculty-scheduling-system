<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountThrottle;
use App\Services\MfaChallengeKey;
use App\Services\SecurityAuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /**
     * A precomputed bcrypt hash used to keep the login path's password
     * verification work constant when the supplied email does not match any
     * account. This avoids the timing side-channel where an unknown email
     * skipped `Hash::check` entirely. The hash is a fixed, valid bcrypt digest
     * (not generated per request) and is not a real account credential.
     */
    public const DUMMY_PASSWORD_HASH = '$2y$12$TVkwur/L.496vQ5ba8n9duEZqQyy3ev2nzCQ1y5j.00dEpXxaRKOm';

    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        // Account-scoped brute-force counter (SEC-P3-03). It supplements the
        // per-IP route throttle: changing address does not reset it. It is keyed
        // by a digest of the normalised e-mail and answers unknown and existing
        // accounts identically, so the gate reveals nothing about existence.
        $accountKey = AccountThrottle::loginKey($validated['email']);

        if (AccountThrottle::tooManyAttempts($accountKey, AccountThrottle::LOGIN_MAX_ATTEMPTS)) {
            // Audited without the address itself: the reference is the same
            // keyed digest the counter uses, so the record correlates an
            // account's failures without holding an e-mail address.
            SecurityAuditLog::record(
                SecurityAuditLog::LOGIN_THROTTLED,
                SecurityAuditLog::CATEGORY_AUTHENTICATION,
                [
                    'outcome' => 'blocked',
                    'reason' => 'account_limit',
                    'account_ref' => SecurityAuditLog::accountRef($validated['email']),
                ],
                $request,
                SecurityAuditLog::LEVEL_WARNING,
            );

            return response()->json([
                'message' => 'Too many failed sign-in attempts. Please try again later.',
            ], 429);
        }

        $user = User::where('email', $validated['email'])->first();

        // A wrong password is an authentication failure, not a malformed
        // request. Returning 422 (via ValidationException) told the client the
        // request body was wrong and left it inspecting individual fields, when
        // the actionable answer is "these credentials are incorrect" — which is
        // what 401 means. The frontend reads `message`, so the copy is unchanged.
        //
        // Unknown emails still run a password-hash comparison against a dummy
        // hash so the login path does not short-circuit `Hash::check` and
        // leak account existence through timing (SEC-P3-09).
        if (!$user) {
            Hash::check($validated['password'], self::DUMMY_PASSWORD_HASH);

            AccountThrottle::recordFailure($accountKey);

            $this->recordLoginFailure($request, $validated['email']);

            return response()->json([
                'message' => 'The provided credentials are incorrect.',
            ], 401);
        }

        if (!Hash::check($validated['password'], $user->password)) {
            AccountThrottle::recordFailure($accountKey);

            $this->recordLoginFailure($request, $validated['email']);

            return response()->json([
                'message' => 'The provided credentials are incorrect.',
            ], 401);
        }

        // The password factor succeeded, so this account's failure counter is
        // cleared: a genuine sign-in never counts toward the limit, and a user
        // is not left throttled by earlier typos.
        AccountThrottle::clear($accountKey);

        // Defense-in-depth: only Admin/Department Head accounts may log in.
        // The rejection answers exactly what a wrong password or an unknown
        // address answers — 401 with the generic credentials message
        // (SEC-P3-09A). A distinct 403 here told an unauthenticated caller that
        // the password it had just supplied was correct for an existing
        // account, which is a credential-validity oracle. The distinction
        // between an authentication failure and a role rejection is kept
        // internally: the audit record below names the account and the fixed
        // reason.
        if ($user->role !== 'admin') {
            // The password was correct, so the account is known here and its ID
            // is safe to record; the rejection reason is a fixed value.
            SecurityAuditLog::record(
                SecurityAuditLog::LOGIN_ROLE_REJECTED,
                SecurityAuditLog::CATEGORY_AUTHENTICATION,
                [
                    'outcome' => 'blocked',
                    'reason' => 'role_not_permitted',
                    'user_id' => $user->id,
                ],
                $request,
                SecurityAuditLog::LEVEL_WARNING,
            );

            return response()->json([
                'message' => 'The provided credentials are incorrect.',
            ], 401);
        }

        // If the admin has not yet enrolled MFA, still establish authentication
        // so the user can access the MFA enrollment functions. The
        // EnsureUserIsAdmin middleware will block admin routes until MFA
        // is enrolled, and the frontend handles the redirect.
        if ($user->role === 'admin' && ! $user->hasMfaEnabled()) {
            // Record the restricted login for audit purposes.
            SecurityAuditLog::record(
                SecurityAuditLog::LOGIN_SUCCEEDED,
                SecurityAuditLog::CATEGORY_AUTHENTICATION,
                [
                    // The single-factor sign-in itself completed and a token was
                    // issued, which is what this event means; the restricted
                    // state is carried by the fixed reason rather than by a
                    // fifth outcome value outside the documented set
                    // (SEC-P3-04). Admin access is still withheld: the admin
                    // middleware answers 403 until MFA is enrolled.
                    'outcome' => 'success',
                    'reason' => 'mfa_enrollment_required',
                    'method' => 'password',
                    'user_id' => $user->id,
                ],
                $request,
            );

            // Establish browser session for stateful authentication.
            if ($request->hasSession()) {
                Auth::login($user);
                $request->session()->regenerate();
            }

            // A sign-in retires only the token this browser session already
            // held; tokens belonging to other devices are left alone, so
            // multi-device sign-in works (SEC-P3-10B). The restricted state
            // itself is enforced per request from the account's MFA status by
            // EnsureUserIsAdmin, not by limiting the account to one token.
            $this->revokeSessionIssuedToken($request, $user);

            $token = $user->createToken('api-token');

            if ($request->hasSession()) {
                $request->session()->put('auth_token_id', $token->accessToken->id);
            }

            return response()->json([
                'user' => $user->only(['id', 'name', 'email', 'role']),
                'token' => $token->plainTextToken,
                'mfa_required' => true,
                'mfa_enrolled' => false,
                'restricted' => true,
                'message' => 'MFA enrollment required. Complete MFA enrollment to access the admin panel.',
            ]);
        }

        // If MFA is enabled, do not issue a token or establish a session yet.
        // Return the existing unauthenticated challenge.
        if ($user->hasMfaEnabled()) {
            $challengeToken = Str::random(64);
            $expiresAt = now()->addMinutes(5);

            // The expiry is stored as a scalar Unix timestamp, never as a date
            // object: the database cache serialises this array, and reading an
            // object back through it is what produced an uncaught Error in the
            // verification endpoint.
            // Stored under a digest of the token, never the token itself: a
            // cache dump must not contain a replayable challenge (SEC-P3-13).
            //
            // The account's current challenge generation is stamped into the
            // payload. A password change, an MFA disable or a completed
            // enrollment rotates it, and verification refuses a challenge whose
            // generation is no longer current (SEC-P3-13A).
            Cache::put(MfaChallengeKey::for($challengeToken), [
                'user_id' => $user->id,
                'expires_at' => $expiresAt->getTimestamp(),
                'attempts' => 0,
                'epoch' => MfaChallengeKey::currentEpoch($user->id),
            ], $expiresAt);

            // Password factor accepted; the sign-in is not complete until the
            // second factor is verified, so no success record is written here.
            SecurityAuditLog::record(
                SecurityAuditLog::MFA_CHALLENGE_ISSUED,
                SecurityAuditLog::CATEGORY_MFA,
                [
                    'outcome' => 'pending',
                    'reason' => 'second_factor_required',
                    'user_id' => $user->id,
                ],
                $request,
            );

            return response()->json([
                'mfa_required' => true,
                'challenge' => $challengeToken,
                'expires_in' => 300,
            ]);
        }

        // Establish a browser session only for stateful (first-party SPA)
        // requests. Bearer-token clients continue to use the token below.
        if ($request->hasSession()) {
            Auth::login($user);
            $request->session()->regenerate();
        }

        // Same policy on the single-factor path: signing in here must not sign
        // the account out everywhere (SEC-P3-10B).
        $this->revokeSessionIssuedToken($request, $user);

        $token = $user->createToken('api-token');

        if ($request->hasSession()) {
            // Remember which token belongs to this browser session so logout
            // can revoke it even when the session guard wins over the bearer
            // token. This is a token ID, never a token value.
            $request->session()->put('auth_token_id', $token->accessToken->id);
        }

        // Single-factor sign-in completed. MFA-enabled accounts are recorded as
        // a success by MfaController::verify instead.
        SecurityAuditLog::record(
            SecurityAuditLog::LOGIN_SUCCEEDED,
            SecurityAuditLog::CATEGORY_AUTHENTICATION,
            [
                'outcome' => 'success',
                'method' => 'password',
                'user_id' => $user->id,
            ],
            $request,
        );

        return response()->json([
            'user' => $user->only(['id', 'name', 'email', 'role']),
            'token' => $token->plainTextToken,
        ]);
    }

    public function logout(Request $request)
    {
        $user = $request->user();

        if ($user instanceof User) {
            $accessToken = $user->currentAccessToken();

            if ($accessToken instanceof PersonalAccessToken) {
                $accessToken->delete();
            } else {
                // The session guard took precedence. Revoke the token issued
                // to this session, plus any bearer token presented with the
                // request, but only when it belongs to this same user.
                $this->revokeSessionIssuedToken($request, $user);
                $this->revokePresentedBearerToken($request, $user);
            }
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Logged out successfully']);
    }

    public function me(Request $request)
    {
        return response()->json($request->user()->only(['id', 'name', 'email', 'role']));
    }

    /**
     * One record shape for both failed-password branches.
     *
     * It deliberately carries no user ID: an unknown address and a wrong
     * password for an existing account must produce identical context apart
     * from the account reference derived from the submitted address, so the
     * log is not an account-existence oracle.
     */
    private function recordLoginFailure(Request $request, string $email): void
    {
        SecurityAuditLog::record(
            SecurityAuditLog::LOGIN_FAILED,
            SecurityAuditLog::CATEGORY_AUTHENTICATION,
            [
                'outcome' => 'failure',
                'reason' => 'invalid_credentials',
                'account_ref' => SecurityAuditLog::accountRef($email),
            ],
            $request,
            SecurityAuditLog::LEVEL_WARNING,
        );
    }

    private function revokeSessionIssuedToken(Request $request, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $tokenId = $request->session()->get('auth_token_id');

        if (is_numeric($tokenId)) {
            // Scope the delete through the authenticated user's relationship so
            // a session value can never delete another user's token.
            $user->tokens()->whereKey($tokenId)->delete();
        }
    }

    private function revokePresentedBearerToken(Request $request, User $user): void
    {
        $plainTextToken = $request->bearerToken();

        if (! $plainTextToken) {
            return;
        }

        $accessToken = PersonalAccessToken::findToken($plainTextToken);

        if (! $accessToken) {
            return;
        }

        if ($accessToken->tokenable_type !== $user->getMorphClass()
            || (string) $accessToken->tokenable_id !== (string) $user->getKey()) {
            return;
        }

        $accessToken->delete();
    }
}


/**
 * AuthController
 *
 * Handles authentication API actions:
 * - login(): authenticate an admin user and generate an API token
 *            (non-admin roles are rejected — faculty are records, not users)
 *            If MFA is enabled, returns an MFA challenge instead of a token.
 * - logout(): invalidate the current API token
 * - me(): retrieve information about the authenticated user
 */
