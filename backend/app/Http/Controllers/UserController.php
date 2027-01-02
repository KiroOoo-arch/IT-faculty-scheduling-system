<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AccountThrottle;
use App\Services\MfaChallengeKey;
use App\Services\SecurityAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class UserController extends Controller
{
    public function index()
    {
        return response()->json(User::all());
    }

    public function show(User $user)
    {
        return response()->json($user);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'     => 'required|string',
            'email'    => 'required|email|unique:users',
            // Twelve characters, and no composition rules: this is the only
            // place an account password is chosen, so it is the only place a
            // minimum can be enforced; there is no client-side rule to keep in
            // step. Length is the requirement that actually helps, and there is
            // deliberately no character-class rule to game.
            'password' => 'required|string|min:12|max:255',
            'role'     => 'required|string|in:admin',
            // Only consulted to confirm the acting administrator. Never stored.
            'current_password' => 'sometimes|string',
        ]);

        // Minting an administrator account is a reauthenticated action
        // (SEC-P3-04): the confirmation runs before anything is written, so a
        // missing, wrong or throttled password creates no row at all.
        $denied = $this->requireActorPassword($request, $validated['current_password'] ?? null, 'user_create');

        if ($denied !== null) {
            return $denied;
        }

        unset($validated['current_password']);

        $validated['password'] = Hash::make($validated['password']);
        $user = User::create($validated);
        return response()->json($user, 201);
    }

    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name'     => 'sometimes|string',
            'email'    => 'sometimes|email|unique:users,email,' . $user->id,
            'password' => 'sometimes|string|min:12|max:255',
            'role'     => 'sometimes|string|in:admin',
            // Only consulted when this request actually changes a password.
            'current_password' => 'sometimes|string',
        ]);

        $passwordChanged = isset($validated['password']);

        if ($passwordChanged) {
            // Reauthentication: the acting administrator proves it is still them,
            // with their OWN password — never the target account's. This holds
            // whether the target is the actor or another administrator, and it
            // happens before anything is written, so a failed check changes
            // nothing.
            $denied = $this->requireActorPassword($request, $validated['current_password'] ?? null, 'user_password_change');

            if ($denied !== null) {
                return $denied;
            }

            // Fail closed (SEC-RECOVER-MFA-04): the password change below must
            // never be reported as successful unless outstanding MFA challenges
            // that predate it can be invalidated. Rotating the challenge
            // generation happens BEFORE the password is persisted and before any
            // token is revoked, so a cache outage leaves the password, the
            // tokens and the challenges exactly as they were. A non-store
            // failure is a programming error and is re-thrown rather than
            // disguised as an outage.
            try {
                MfaChallengeKey::invalidateEpoch($user->id);
            } catch (Throwable $e) {
                if (! MfaChallengeKey::isCacheStoreFailure($e)) {
                    throw $e;
                }

                return $this->cacheUnavailableResponse();
            }

            $validated['password'] = Hash::make($validated['password']);
        }

        unset($validated['current_password']);

        $user->update($validated);

        if ($passwordChanged) {
            // Rotating a credential retires the credentials issued under the old
            // one: every token of the account whose password changed is revoked
            // (SEC-P3-10B). Only the target account is affected, and only after
            // the write above succeeded — a rejected reauthentication reaches
            // neither the update nor this delete.
            $user->tokens()->delete();

            // The challenge generation was already rotated fail-closed above,
            // before the password was persisted, so every outstanding challenge
            // that predates this change is refused. The key is derived from this
            // account only, so other accounts' pending challenges are untouched.

            // Browser sessions are a separate credential plane from tokens, so
            // revoking tokens is not enough. Sessions belonging to the account
            // are rejected by Sanctum's AuthenticateSession middleware on their
            // next request: it compares the password hash recorded in each
            // session with the current one, and a password change makes every
            // other session's recorded hash stale.
            //
            // That check is lazy, so the browser that performed the change would
            // remain authenticated until its next request. A self-change ends it
            // here instead, using the same lifecycle as AuthController::logout().
            // The web guard is checked explicitly so a request authenticated by
            // a bearer token can never log out a session that belongs to a
            // different account. Changing another account's password leaves the
            // acting administrator's own session untouched.
            $actor = $request->user();
            $sessionGuard = Auth::guard('web');
            $sessionUser = $sessionGuard->user();

            if ($request->hasSession()
                && $actor instanceof User
                && $actor->is($user)
                && $sessionUser instanceof User
                && $sessionUser->is($user)) {
                $sessionGuard->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
        }

        return response()->json($user);
    }

    /**
     * Require the authenticated actor's current password before a password write.
     *
     * The comparison is against the request's authenticated user, not the target
     * account, so one administrator can never satisfy this by knowing another
     * account's password. Hash::check is used rather than a guard-specific form of
     * Laravel's `current_password` rule because the application authenticates both
     * session (web guard) and bearer-token (Sanctum) requests, and the rule resolves
     * only the guard it is told about.
     *
     * Failures are counted against the acting account, not the target and not the
     * client address (SEC-P3-04): a new session, a new token or a different target
     * keeps the same budget, and the counter fails closed when its store is
     * unreachable. Returns a 429 response when the account is throttled, throws a
     * validation error when the password is missing or wrong, and returns null when
     * the confirmation succeeded — no path writes anything before that point.
     */
    private function requireActorPassword(Request $request, ?string $currentPassword, string $action): ?JsonResponse
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw ValidationException::withMessages([
                'current_password' => $this->reauthFailureMessage($action),
            ]);
        }

        $key = AccountThrottle::reauthKey($actor->getKey());

        if (AccountThrottle::tooManyAttempts($key, AccountThrottle::REAUTH_MAX_ATTEMPTS)) {
            SecurityAuditLog::record(
                SecurityAuditLog::REAUTH_THROTTLED,
                SecurityAuditLog::CATEGORY_AUTHENTICATION,
                [
                    'outcome' => 'blocked',
                    'reason' => 'account_limit',
                    'action' => $action,
                    'user_id' => $actor->id,
                ],
                $request,
                SecurityAuditLog::LEVEL_WARNING,
            );

            return response()->json([
                'message' => 'Too many failed password confirmations. Please try again later.',
            ], 429);
        }

        $supplied = is_string($currentPassword) && $currentPassword !== '';

        if (! $supplied || ! Hash::check($currentPassword, $actor->password)) {
            // Only a password that was actually supplied consumes the budget: an
            // empty field is a malformed request, and counting it would let a
            // stray form submit exhaust a legitimate administrator's allowance.
            if ($supplied) {
                AccountThrottle::recordFailure($key);
            }

            SecurityAuditLog::record(
                SecurityAuditLog::REAUTH_FAILED,
                SecurityAuditLog::CATEGORY_AUTHENTICATION,
                [
                    'outcome' => 'failure',
                    'reason' => $supplied ? 'invalid_password' : 'missing_password',
                    'action' => $action,
                    'user_id' => $actor->id,
                ],
                $request,
                SecurityAuditLog::LEVEL_WARNING,
            );

            // One message for missing and for wrong: the caller learns only that
            // reauthentication did not succeed.
            throw ValidationException::withMessages([
                'current_password' => $this->reauthFailureMessage($action),
            ]);
        }

        // The confirmation succeeded, so this account's failures are forgotten: a
        // genuine confirmation never counts, and an earlier typo does not linger.
        AccountThrottle::clear($key);

        return null;
    }

    /** One fixed sentence per guarded action, so a refusal reveals nothing else. */
    private function reauthFailureMessage(string $action): string
    {
        return match ($action) {
            'user_create' => 'Your current password is required to create an administrator account.',
            'user_delete' => 'Your current password is required to delete an account.',
            default => 'Your current password is required to change a password.',
        };
    }

    /**
     * The one response for an unavailable cache backend while rotating an MFA
     * challenge generation (SEC-RECOVER-MFA-04).
     *
     * 503, not 500: the request is well formed and the failure is temporary
     * infrastructure. No password is written, no token is revoked and no
     * challenge is invalidated, so the account is left exactly as it was. Only a
     * fixed message and a fixed category are logged — never the exception text,
     * its trace, the cache contents or a challenge.
     */
    private function cacheUnavailableResponse(): JsonResponse
    {
        Log::warning('MFA challenge generation could not be rotated for a password change.', [
            'failure_category' => 'mfa_challenge_epoch_unavailable',
        ]);

        return response()->json([
            'message' => 'Service temporarily unavailable. Please try again shortly.',
        ], 503);
    }

    public function destroy(Request $request, User $user)
    {
        // Safety guard: never delete yourself, and never delete the last admin
        // (otherwise the system would be permanently locked out).
        if ($user->id === $request->user()->id) {
            return response()->json(['message' => 'You cannot delete your own account.'], 422);
        }

        $adminCount = User::where('role', 'admin')->count();
        if ($user->role === 'admin' && $adminCount <= 1) {
            return response()->json(['message' => 'Cannot delete the last admin account.'], 422);
        }

        // Deleting an account removes a credential, so it requires the acting
        // administrator's own password (SEC-P3-04). The guards above only read
        // state and write nothing, so they stay ahead of the confirmation; a
        // missing, wrong or throttled password deletes nothing.
        $validated = $request->validate([
            'current_password' => 'sometimes|string',
        ]);

        $denied = $this->requireActorPassword($request, $validated['current_password'] ?? null, 'user_delete');

        if ($denied !== null) {
            return $denied;
        }

        $user->delete();
        return response()->json(['message' => 'User deleted successfully']);
    }
}

/**
 * UserController
 *
 * Handles admin account API actions (faculty are records, not users):
 * - index(): list all users
 * - show(): get one user
 * - store(): create a new admin user
 * - update(): edit an existing user
 * - destroy(): delete a user (never the last admin or yourself)
 */
