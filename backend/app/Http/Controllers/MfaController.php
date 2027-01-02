<?php

namespace App\Http\Controllers;

use App\Models\MfaRecoveryCode;
use App\Models\User;
use App\Services\AccountThrottle;
use App\Services\MfaChallengeKey;
use App\Services\SecurityAuditLog;
use App\Support\UserSessionRevoker;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use PragmaRX\Google2FA\Google2FA;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

class MfaController extends Controller
{
    private Google2FA $google2fa;

    public function __construct()
    {
        $this->google2fa = new Google2FA();
        // Standard TOTP: 6-digit codes, 30-second time steps, 1-step clock drift tolerance
        $this->google2fa->setWindow(1);
    }

    /**
     * Check MFA enrollment status for the authenticated user.
     */
    public function status(Request $request)
    {
        $user = $request->user();

        // Non-admin users are denied from MFA management endpoints.
        $denied = $this->deniesNonAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        return response()->json([
            'mfa_enabled' => $user->hasMfaEnabled(),
            'recovery_codes_remaining' => $user->hasMfaEnabled()
                ? $user->mfaRecoveryCodes()->whereNull('used_at')->count()
                : 0,
        ]);
    }

    /**
     * Start MFA enrollment. Requires current password.
     * Returns a temporary secret and QR code. MFA is NOT enabled yet.
     */
    public function enroll(Request $request)
    {
        $denied = $this->deniesNonAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        $validated = $request->validate([
            'password' => 'required|string',
        ]);

        $user = $request->user();

        if (!Hash::check($validated['password'], $user->password)) {
            $this->recordReauthFailure($request, $user, 'mfa_enroll', 'invalid_password');

            return response()->json(['message' => 'Incorrect password.'], 401);
        }

        if ($user->hasMfaEnabled()) {
            return response()->json(['message' => 'MFA is already enabled.'], 422);
        }

        // Generate a cryptographically secure TOTP secret
        $secret = $this->google2fa->generateSecretKey(32);

        // Encrypt and store temporarily (not yet enabled). Reset any prior
        // consumed TOTP time-step so a fresh secret starts clean.
        $user->mfa_secret = Crypt::encryptString($secret);
        $user->mfa_last_totp_step = null;
        $user->save();

        // Generate otpauth URI
        $companyName = config('app.name', 'IT Faculty Scheduling');
        $otpauthUri = $this->google2fa->getQRCodeUrl(
            $companyName,
            $user->email,
            $secret
        );

        // Generate QR code as SVG
        $renderer = new ImageRenderer(
            new RendererStyle(200),
            new SvgImageBackEnd()
        );
        $writer = new Writer($renderer);
        $qrCodeSvg = $writer->writeString($otpauthUri);

        // Create a temporary enrollment challenge (10 minutes)
        $enrollmentToken = Str::random(64);
        Cache::put("mfa_enroll:{$user->id}", $enrollmentToken, now()->addMinutes(10));

        // The secret, the otpauth URI and the enrollment token are all
        // sensitive and are deliberately absent from the record.
        SecurityAuditLog::record(
            SecurityAuditLog::MFA_ENROLLMENT_STARTED,
            SecurityAuditLog::CATEGORY_MFA,
            [
                'outcome' => 'pending',
                'reason' => 'enrollment_started',
                'user_id' => $user->id,
            ],
            $request,
        );

        return response()->json([
            'enrollment_token' => $enrollmentToken,
            'secret' => $secret,
            'qr_code_svg' => $qrCodeSvg,
            'otpauth_uri' => $otpauthUri,
        ]);
    }

    /**
     * Confirm MFA enrollment. Requires enrollment token and valid TOTP code.
     * Enables MFA and generates recovery codes.
     */
    public function enrollConfirm(Request $request)
    {
        $denied = $this->deniesNonAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        $validated = $request->validate([
            'enrollment_token' => 'required|string',
            'code' => 'required|string|size:6',
        ]);

        $user = $request->user();

        // Verify enrollment token
        $storedToken = Cache::get("mfa_enroll:{$user->id}");
        if (!$storedToken || !hash_equals($storedToken, $validated['enrollment_token'])) {
            $this->recordReauthFailure($request, $user, 'mfa_enroll_confirm', 'enrollment_invalid');

            return response()->json(['message' => 'Enrollment session expired. Please start again.'], 422);
        }

        if ($user->hasMfaEnabled()) {
            return response()->json(['message' => 'MFA is already enabled.'], 422);
        }

        if (!$user->mfa_secret) {
            $this->recordReauthFailure($request, $user, 'mfa_enroll_confirm', 'enrollment_invalid');

            return response()->json(['message' => 'No enrollment in progress. Please start again.'], 422);
        }

        // Decrypt secret and verify TOTP code strictly newer than any
        // previously consumed step (clock drift tolerance: 1 step = 30 seconds).
        // Pass integer 0 (never null) so Google2FA v9.1.0 always returns the
        // matched integer time-step rather than boolean true.
        $secret = Crypt::decryptString($user->mfa_secret);
        $preMatchedStep = $this->google2fa->verifyKeyNewer(
            $secret,
            $validated['code'],
            $user->mfa_last_totp_step ?? 0,
            1
        );

        if (! is_int($preMatchedStep)) {
            $this->recordReauthFailure($request, $user, 'mfa_enroll_confirm', 'invalid_code');

            return response()->json(['message' => 'Invalid authenticator code.'], 422);
        }

        // Fail closed (SEC-RECOVER-MFA-06): MFA enrollment must never be
        // reported as successful unless outstanding MFA challenges that predate
        // it can be invalidated. Rotating the challenge generation happens
        // BEFORE MFA is enabled, tokens are revoked, or recovery codes are
        // issued, so a cache outage leaves the account in its pre-enrollment
        // state.
        if ($unavailable = $this->invalidateChallengeEpoch($user)) {
            return $unavailable;
        }

        // Revoke existing database-backed sessions, enable MFA, record the
        // consumed TOTP time-step, revoke every existing Sanctum token and
        // issue the new recovery codes as one database transaction
        // (SEC-P3-10D-A, F-3). Locking the user row serializes concurrent
        // confirmations and prevents replay of the same TOTP step.
        $outcome = DB::transaction(function () use ($user, $validated) {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser || $lockedUser->hasMfaEnabled() || ! $lockedUser->mfa_secret) {
                return ['status' => 'invalid_state', 'codes' => []];
            }

            $lockedSecret = Crypt::decryptString($lockedUser->mfa_secret);
            $matchedStep = $this->google2fa->verifyKeyNewer(
                $lockedSecret,
                $validated['code'],
                $lockedUser->mfa_last_totp_step ?? 0,
                1
            );

            if (! is_int($matchedStep)) {
                return ['status' => 'invalid_code', 'codes' => []];
            }

            // Revoke all existing database-backed sessions for this user BEFORE
            // committing MFA enablement so a revocation failure rolls back the
            // transaction and never leaves pre-MFA sessions alive (F-3).
            UserSessionRevoker::revokeForUser($lockedUser->id);

            $lockedUser->mfa_last_totp_step = $matchedStep;
            $lockedUser->mfa_enabled_at = now();
            $lockedUser->save();

            // Invalidate all existing Sanctum tokens so that sessions issued
            // before MFA enrollment cannot bypass the second factor.
            $lockedUser->tokens()->delete();

            return ['status' => 'enabled', 'codes' => $this->generateRecoveryCodes($lockedUser)];
        });

        if ($outcome['status'] === 'invalid_state') {
            return response()->json(['message' => 'MFA is already enabled or enrollment is no longer in progress.'], 422);
        }

        if ($outcome['status'] !== 'enabled') {
            $this->recordReauthFailure($request, $user, 'mfa_enroll_confirm', 'invalid_code');

            return response()->json(['message' => 'Invalid authenticator code.'], 422);
        }

        $recoveryCodes = $outcome['codes'];

        // Current-request session invalidation, cache cleanup, audit logging and
        // the response run after commit; database-backed session revocation for
        // all of this user's sessions already completed inside the transaction
        // above (F-3).

        // Invalidate the current stateful browser session for the same reason.
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        // Clear enrollment cache
        Cache::forget("mfa_enroll:{$user->id}");

        // Recorded without the recovery codes themselves.
        SecurityAuditLog::record(
            SecurityAuditLog::MFA_ENROLLMENT_COMPLETED,
            SecurityAuditLog::CATEGORY_MFA,
            [
                'outcome' => 'success',
                'action' => 'mfa_enroll_confirm',
                'user_id' => $user->id,
            ],
            $request,
        );

        return response()->json([
            'message' => 'MFA enabled successfully.',
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    /**
     * Verify MFA code during login. Public endpoint, requires challenge token.
     */
    public function verify(Request $request)
    {
        $validated = $request->validate([
            'challenge' => 'required|string',
            'code' => 'required|string',
            'use_recovery_code' => 'boolean',
        ]);

        // The client's challenge token is a credential; the cache keys for the
        // payload and for its consumption lock are SHA-256 digests of it, so no
        // cache dump or lock name carries a usable token (SEC-P3-13).
        $challengeKey = MfaChallengeKey::for($validated['challenge']);

        // Cache::pull() is NOT atomic (it's get() + forget() with a race window).
        // Use a file-based lock to serialize challenge consumption.
        try {
            $lock = Cache::lock(MfaChallengeKey::lockFor($validated['challenge']), 10);

            $challengeData = $lock->block(5, function () use ($challengeKey) {
                $data = Cache::get($challengeKey);
                if ($data) {
                    Cache::forget($challengeKey);
                }
                return $data;
            });
        } catch (LockTimeoutException $e) {
            return response()->json(['message' => 'Too many concurrent requests. Please try again.'], 429);
        } catch (Throwable $e) {
            // A cache or lock backend failure is an infrastructure outage, not a
            // verification result: the caller gets a controlled 503 and nothing
            // is issued. Only store failures are translated; a programming error
            // is re-thrown instead of being disguised as an outage (SEC-P3-13A).
            if (! MfaChallengeKey::isCacheStoreFailure($e)) {
                throw $e;
            }

            return $this->cacheUnavailableResponse();
        }

        if (!$challengeData) {
            return response()->json(['message' => 'Challenge expired or invalid. Please log in again.'], 422);
        }

        // Check expiration. The expiry is stored as a scalar Unix timestamp; a
        // numeric string from an older entry is accepted explicitly. Anything
        // else (null, array, object, __PHP_Incomplete_Class, malformed string)
        // is treated as an invalid challenge instead of being cast to a string —
        // casting an unserialisable object was what raised an uncaught Error
        // (HTTP 500) before this guard existed.
        $expiresAtRaw = $challengeData['expires_at'] ?? null;
        $expiresAt = is_int($expiresAtRaw)
            ? $expiresAtRaw
            : (is_string($expiresAtRaw) && ctype_digit($expiresAtRaw) ? (int) $expiresAtRaw : null);

        if ($expiresAt === null) {
            return response()->json(['message' => 'Challenge expired or invalid. Please log in again.'], 422);
        }

        if (now()->getTimestamp() > $expiresAt) {
            return response()->json(['message' => 'Challenge expired. Please log in again.'], 422);
        }

        // Rate limiting: max 5 attempts per challenge
        if (($challengeData['attempts'] ?? 0) >= 5) {
            SecurityAuditLog::record(
                SecurityAuditLog::MFA_CHALLENGE_EXHAUSTED,
                SecurityAuditLog::CATEGORY_MFA,
                [
                    'outcome' => 'blocked',
                    'reason' => 'challenge_attempt_limit',
                    'user_id' => $this->userIdFromChallenge($challengeData),
                ],
                $request,
                SecurityAuditLog::LEVEL_WARNING,
            );

            return response()->json(['message' => 'Too many attempts. Please log in again.'], 429);
        }

        $user = User::find($challengeData['user_id']);
        if (!$user || !$user->hasMfaEnabled()) {
            return response()->json(['message' => 'Invalid challenge.'], 422);
        }

        // The challenge belongs to the account generation that existed when it
        // was issued. A password change, an MFA disable or a completed
        // enrollment rotates that generation, so a challenge from before the
        // change is refused here even though its own TTL has not elapsed
        // (SEC-P3-13A). A missing generation is a refusal, never a match: a
        // flushed or evicted key must not revive an outstanding challenge.
        $epochMatches = $this->challengeEpochMatches($user->id, $challengeData['epoch'] ?? null);

        if ($epochMatches === null) {
            return $this->cacheUnavailableResponse();
        }

        if (! $epochMatches) {
            return response()->json(['message' => 'Challenge expired or invalid. Please log in again.'], 422);
        }

        // Account-scoped second-factor counter (SEC-P3-03). Unlike the
        // per-challenge cap above, it survives a newly issued challenge, so
        // restarting the login flow does not restore the attempt budget. It is
        // keyed by a digest of the user ID, never a code or a token.
        $accountKey = AccountThrottle::mfaKey($user->id);

        if (AccountThrottle::tooManyAttempts($accountKey, AccountThrottle::MFA_MAX_ATTEMPTS)) {
            SecurityAuditLog::record(
                SecurityAuditLog::MFA_THROTTLED,
                SecurityAuditLog::CATEGORY_MFA,
                [
                    'outcome' => 'blocked',
                    'reason' => 'account_limit',
                    'user_id' => $user->id,
                ],
                $request,
                SecurityAuditLog::LEVEL_WARNING,
            );

            return response()->json([
                'message' => 'Too many failed verification attempts. Please log in again later.',
            ], 429);
        }

        $code = $validated['code'];
        $useRecoveryCode = $validated['use_recovery_code'] ?? false;

        // The challenge has already been pulled from cache, so every attempt —
        // accepted or rejected — uses one of its attempt slots. A successful
        // attempt never re-stores the challenge, so the increment is only
        // observable on rejection.
        $challengeData['attempts'] = ($challengeData['attempts'] ?? 0) + 1;

        if ($useRecoveryCode) {
            // Matching is a read: the code is compared against the account's
            // unused codes, and its consumption happens inside the transaction
            // below so that a failure leaves it unused.
            $recoveryCode = $user->mfaRecoveryCodes()
                ->whereNull('used_at')
                ->get()
                ->first(function ($rc) use ($code) {
                    return Hash::check($code, $rc->code_hash);
                });

            if (!$recoveryCode) {
                return $this->rejectInvalidCode(
                    $request,
                    $challengeData,
                    $challengeKey,
                    $expiresAt,
                    $accountKey,
                    $user,
                    true,
                );
            }

            // SEC-P3-10E-A & SEC-RECOVER-MFA-06R: lock the account row,
            // revalidate MFA is still enabled, consume the recovery code,
            // retire every token issued before this recovery event and issue
            // the replacement token as one unit of work.
            $outcome = DB::transaction(function () use ($user, $recoveryCode) {
                $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
                if (! $lockedUser || ! $lockedUser->hasMfaEnabled()) {
                    return ['status' => 'mfa_disabled', 'token' => null];
                }

                // Conditional on `used_at` remaining null, so two concurrent
                // requests holding the same code cannot both consume it: the
                // second update matches no row.
                $consumed = MfaRecoveryCode::where('id', $recoveryCode->id)
                    ->whereNull('used_at')
                    ->update(['used_at' => now()]);

                if (! $consumed) {
                    // Nothing has been written yet, so committing this empty
                    // transaction is harmless.
                    return ['status' => 'invalid_code', 'token' => null];
                }

                // A recovery code is used when the authenticator itself is
                // lost, so all prior database-backed sessions and Sanctum
                // tokens issued before it are retired inside this transaction
                // before issuing the replacement token (SEC-P3-10B, F-3). A
                // session-revocation failure rolls back recovery-code
                // consumption and prevents token/session issuance.
                UserSessionRevoker::revokeForUser($lockedUser->id);
                $lockedUser->tokens()->delete();

                return ['status' => 'issued', 'token' => $lockedUser->createToken('api-token')];
            });

            if ($outcome['status'] === 'mfa_disabled') {
                return response()->json(['message' => 'Invalid challenge.'], 422);
            }

            if ($outcome['status'] !== 'issued') {
                // A concurrent request consumed the code between the read above
                // and the transaction: nothing was written, and the request is
                // rejected exactly as an invalid code always has been.
                return $this->rejectInvalidCode(
                    $request,
                    $challengeData,
                    $challengeKey,
                    $expiresAt,
                    $accountKey,
                    $user,
                    true,
                );
            }

            $token = $outcome['token'];
        } else {
            // Verify TOTP code inside the row-locked transaction using
            // verifyKeyNewer() with integer fallback 0 (never null) so the same
            // 6-digit code cannot be replayed across separate challenges within
            // the +/-1 clock-drift window. A TOTP sign-in is an ordinary login:
            // tokens held by the account's other devices are left in place
            // (SEC-P3-10B).
            $outcome = DB::transaction(function () use ($user, $code) {
                $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
                if (! $lockedUser || ! $lockedUser->hasMfaEnabled()) {
                    return ['status' => 'mfa_disabled', 'token' => null];
                }

                $lockedSecret = Crypt::decryptString($lockedUser->mfa_secret);
                $matchedStep = $this->google2fa->verifyKeyNewer(
                    $lockedSecret,
                    $code,
                    $lockedUser->mfa_last_totp_step ?? 0,
                    1
                );

                if (! is_int($matchedStep)) {
                    return ['status' => 'invalid_code', 'token' => null];
                }

                $lockedUser->mfa_last_totp_step = $matchedStep;
                $lockedUser->save();

                return ['status' => 'issued', 'token' => $lockedUser->createToken('api-token')];
            });

            if ($outcome['status'] === 'mfa_disabled') {
                return response()->json(['message' => 'Invalid challenge.'], 422);
            }

            if ($outcome['status'] !== 'issued') {
                return $this->rejectInvalidCode(
                    $request,
                    $challengeData,
                    $challengeKey,
                    $expiresAt,
                    $accountKey,
                    $user,
                    false,
                );
            }

            $token = $outcome['token'];
        }

        // Everything below runs only after the recovery transaction (if any)
        // committed: no success is recorded and no browser session is
        // established for a sign-in whose token issuance did not complete.

        // The second factor succeeded: clear the account's failure counter so
        // the next sign-in starts from zero.
        AccountThrottle::clear($accountKey);

        SecurityAuditLog::record(
            SecurityAuditLog::MFA_SUCCEEDED,
            SecurityAuditLog::CATEGORY_MFA,
            [
                'outcome' => 'success',
                'method' => $useRecoveryCode ? 'recovery_code' : 'totp',
                'user_id' => $user->id,
            ],
            $request,
        );

        if ($useRecoveryCode) {
            // A separate, rare fact worth its own record: one of the account's
            // recovery codes was consumed. The code itself is never recorded.
            SecurityAuditLog::record(
                SecurityAuditLog::MFA_RECOVERY_CODE_USED,
                SecurityAuditLog::CATEGORY_MFA,
                [
                    'outcome' => 'success',
                    'method' => 'recovery_code',
                    'user_id' => $user->id,
                ],
                $request,
            );
        }

        // Challenge consumed — do NOT re-store it. The pull() already removed it
        // from cache, so the challenge can never be reused.

        // Establish a browser session only for stateful (first-party SPA)
        // requests, and only after the second factor and the token issuance
        // above have completed. Non-browser MFA clients still need the token;
        // stateful browsers also get it during the transition, but the session
        // records its ID so logout can revoke it later.
        if ($request->hasSession()) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
            $request->session()->put('auth_token_id', $token->accessToken->id);
        }

        return response()->json([
            'user' => $user->only(['id', 'name', 'email', 'role']),
            'token' => $token->plainTextToken,
        ]);
    }

    /**
     * Regenerate recovery codes. Requires password and current TOTP code.
     */
    public function regenerateRecoveryCodes(Request $request)
    {
        $denied = $this->deniesNonAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        $validated = $request->validate([
            'password' => 'required|string',
            'code' => 'required|string|size:6',
        ]);

        $user = $request->user();

        if (!Hash::check($validated['password'], $user->password)) {
            $this->recordReauthFailure($request, $user, 'mfa_recovery_codes_regenerate', 'invalid_password');

            return response()->json(['message' => 'Incorrect password.'], 401);
        }

        if (!$user->hasMfaEnabled()) {
            return response()->json(['message' => 'MFA is not enabled.'], 422);
        }

        // Verify TOTP code strictly newer than the last consumed step, persist
        // the matched step, invalidate the old codes, and write the replacements
        // atomically in one row-locked transaction.
        $recoveryCodes = DB::transaction(function () use ($user, $validated) {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser || ! $lockedUser->hasMfaEnabled()) {
                return null;
            }

            $lockedSecret = Crypt::decryptString($lockedUser->mfa_secret);
            $matchedStep = $this->google2fa->verifyKeyNewer(
                $lockedSecret,
                $validated['code'],
                $lockedUser->mfa_last_totp_step ?? 0,
                1
            );

            if (! is_int($matchedStep)) {
                return null;
            }

            $lockedUser->mfa_last_totp_step = $matchedStep;
            $lockedUser->save();

            $lockedUser->mfaRecoveryCodes()->delete();

            return $this->generateRecoveryCodes($lockedUser);
        });

        if ($recoveryCodes === null) {
            $this->recordReauthFailure($request, $user, 'mfa_recovery_codes_regenerate', 'invalid_code');

            return response()->json(['message' => 'Invalid authenticator code.'], 422);
        }

        SecurityAuditLog::record(
            SecurityAuditLog::MFA_RECOVERY_CODES_REGENERATED,
            SecurityAuditLog::CATEGORY_MFA,
            [
                'outcome' => 'success',
                'action' => 'mfa_recovery_codes_regenerate',
                'user_id' => $user->id,
            ],
            $request,
        );

        return response()->json([
            'message' => 'Recovery codes regenerated.',
            'recovery_codes' => $recoveryCodes,
        ]);
    }

    /**
     * Disable MFA. Requires password and current TOTP code.
     */
    public function disable(Request $request)
    {
        $denied = $this->deniesNonAdmin($request);

        if ($denied !== null) {
            return $denied;
        }

        $validated = $request->validate([
            'password' => 'required|string',
            'code' => 'required|string',
            'use_recovery_code' => 'boolean',
        ]);

        $user = $request->user();

        if (!Hash::check($validated['password'], $user->password)) {
            $this->recordReauthFailure($request, $user, 'mfa_disable', 'invalid_password');

            return response()->json(['message' => 'Incorrect password.'], 401);
        }

        if (!$user->hasMfaEnabled()) {
            return response()->json(['message' => 'MFA is not enabled.'], 422);
        }

        $code = $validated['code'];
        $useRecoveryCode = $validated['use_recovery_code'] ?? false;
        $recoveryCodeId = null;

        if ($useRecoveryCode) {
            $recoveryCode = $user->mfaRecoveryCodes()
                ->whereNull('used_at')
                ->get()
                ->first(function ($rc) use ($code) {
                    return Hash::check($code, $rc->code_hash);
                });

            if (!$recoveryCode) {
                $this->recordReauthFailure($request, $user, 'mfa_disable', 'invalid_code');

                return response()->json(['message' => 'Invalid code.'], 422);
            }

            // Consumption is deferred into the transaction below, so it is
            // undone if anything else in this operation fails (SEC-P3-10D-A).
            $recoveryCodeId = $recoveryCode->id;
        } else {
            $secret = Crypt::decryptString($user->mfa_secret);
            $preMatchedStep = $this->google2fa->verifyKeyNewer(
                $secret,
                $code,
                $user->mfa_last_totp_step ?? 0,
                1
            );

            if (! is_int($preMatchedStep)) {
                $this->recordReauthFailure($request, $user, 'mfa_disable', 'invalid_code');

                return response()->json(['message' => 'Invalid code.'], 422);
            }
        }

        // Fail closed (SEC-RECOVER-MFA-06): MFA disable must never be reported
        // as successful unless outstanding MFA challenges that predate it can
        // be invalidated. Rotating the challenge generation happens BEFORE
        // recovery-code consumption, token revocation, or MFA credential
        // clearing, so a cache outage leaves MFA, recovery codes, and tokens
        // intact.
        if ($unavailable = $this->invalidateChallengeEpoch($user)) {
            return $unavailable;
        }

        // Capture the current browser session ID before entering the transaction
        // so other database-backed sessions for this user are revoked atomically
        // (when using the default connection) before MFA state is cleared (F-3).
        $exceptSessionId = $request->hasSession() ? $request->session()->getId() : null;

        // Consuming the recovery code (or re-verifying TOTP step), revoking other
        // database sessions, revoking the account's tokens, clearing the MFA
        // state/step and deleting the recovery codes are one unit of work
        // (SEC-P3-10D-A, SEC-RECOVER-MFA-06R, F-3). Locking the account row
        // serializes disable against concurrent MFA verification token issuance.
        $disableStatus = DB::transaction(function () use ($user, $recoveryCodeId, $useRecoveryCode, $code, $exceptSessionId) {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser || ! $lockedUser->hasMfaEnabled()) {
                return 'not_enabled';
            }

            if ($recoveryCodeId !== null) {
                // Conditional on `used_at` remaining null, so two concurrent
                // requests holding the same recovery code cannot both consume
                // it: the second update matches no row.
                $consumed = MfaRecoveryCode::where('id', $recoveryCodeId)
                    ->whereNull('used_at')
                    ->update(['used_at' => now()]);

                if (! $consumed) {
                    // Nothing has been written yet, so committing this empty
                    // transaction is harmless.
                    return 'invalid_code';
                }
            } elseif (! $useRecoveryCode) {
                $lockedSecret = Crypt::decryptString($lockedUser->mfa_secret);
                $matchedStep = $this->google2fa->verifyKeyNewer(
                    $lockedSecret,
                    $code,
                    $lockedUser->mfa_last_totp_step ?? 0,
                    1
                );

                if (! is_int($matchedStep)) {
                    return 'invalid_code';
                }
            }

            // Revoke all other database-backed sessions belonging to this user
            // BEFORE revoking tokens or clearing MFA state so a revocation
            // failure rolls back the transaction (F-3). The current session (if
            // present) is excluded here and remains restricted by
            // EnsureUserIsAdmin once MFA is disabled.
            UserSessionRevoker::revokeForUser($lockedUser->id, $exceptSessionId);

            // Revoke every Sanctum personal access token this user holds.
            //
            // Disabling MFA is a security event, not a single-session policy:
            // all bearer tokens issued while the second factor was in place are
            // invalidated, so no device keeps a credential that outlived the
            // MFA state it was issued under. Multi-device sign-in remains
            // supported — each device simply has to authenticate again. This
            // block is reached only after both the password and the second
            // factor above were verified, so a rejected attempt revokes nothing.
            $lockedUser->tokens()->delete();

            // Disable MFA and clear the consumed TOTP step so future enrollment starts fresh.
            $lockedUser->mfa_secret = null;
            $lockedUser->mfa_enabled_at = null;
            $lockedUser->mfa_last_totp_step = null;
            $lockedUser->save();

            // Delete recovery codes
            $lockedUser->mfaRecoveryCodes()->delete();

            return 'disabled';
        });

        if ($disableStatus === 'not_enabled') {
            return response()->json(['message' => 'MFA is not enabled.'], 422);
        }

        if ($disableStatus !== 'disabled') {
            // A concurrent request consumed the recovery code between the read
            // above and the transaction: nothing was written, and the request
            // is rejected exactly as an invalid code always has been.
            $this->recordReauthFailure($request, $user, 'mfa_disable', 'invalid_code');

            return response()->json(['message' => 'Invalid code.'], 422);
        }

        $user->refresh();

        SecurityAuditLog::record(
            SecurityAuditLog::MFA_DISABLED,
            SecurityAuditLog::CATEGORY_MFA,
            [
                'outcome' => 'success',
                'method' => $useRecoveryCode ? 'recovery_code' : 'totp',
                'user_id' => $user->id,
            ],
            $request,
        );

        return response()->json(['message' => 'MFA disabled successfully.']);
    }

    /**
     * Only administrators may manage MFA (SEC-P3-04).
     *
     * These routes sit deliberately outside the `admin` middleware group so an
     * administrator who has not enrolled yet can still reach the enrollment
     * endpoints; the role half of that middleware therefore has to be stated on
     * every endpoint here, before any password, code or token is looked at.
     */
    private function deniesNonAdmin(Request $request): ?JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || $user->role !== 'admin') {
            return response()->json(['message' => 'Forbidden. Admin access required.'], 403);
        }

        return null;
    }

    /**
     * Audit a rejected reauthentication attempt on a sensitive MFA action.
     *
     * `$action` is a fixed identifier for the attempted operation and `$reason`
     * a fixed failure category; neither is built from request input, and the
     * submitted password, code or token is never passed.
     */
    private function recordReauthFailure(Request $request, User $user, string $action, string $reason): void
    {
        SecurityAuditLog::record(
            SecurityAuditLog::MFA_REAUTH_FAILED,
            SecurityAuditLog::CATEGORY_MFA,
            [
                'outcome' => 'failure',
                'reason' => $reason,
                'action' => $action,
                'user_id' => $user->id,
            ],
            $request,
            SecurityAuditLog::LEVEL_WARNING,
        );
    }

    /**
     * Reject an invalid second factor on the login challenge.
     *
     * A wrong TOTP code and an invalid, already used or concurrently consumed
     * recovery code are the same failure for this account, so both go through
     * this one path (SEC-P3-10E-A): record the account-level failure, audit it
     * with a fixed method label, re-store the still-valid challenge with its
     * incremented attempt count, and return the shared 422 response.
     */
    private function rejectInvalidCode(
        Request $request,
        array $challengeData,
        string $challengeKey,
        int $expiresAt,
        string $accountKey,
        User $user,
        bool $useRecoveryCode,
    ): JsonResponse {
        AccountThrottle::recordFailure($accountKey);

        SecurityAuditLog::record(
            SecurityAuditLog::MFA_FAILED,
            SecurityAuditLog::CATEGORY_MFA,
            [
                'outcome' => 'failure',
                'reason' => 'invalid_code',
                'method' => $useRecoveryCode ? 'recovery_code' : 'totp',
                'user_id' => $user->id,
            ],
            $request,
            SecurityAuditLog::LEVEL_WARNING,
        );

        // Re-store the challenge so the user can retry (with incremented
        // attempts), but never re-store one that has already expired: the
        // remaining TTL is derived from the validated integer expiry.
        $remaining = $expiresAt - now()->getTimestamp();
        if ($remaining > 0) {
            try {
                Cache::put($challengeKey, $challengeData, $remaining);
            } catch (Throwable $e) {
                if (! MfaChallengeKey::isCacheStoreFailure($e)) {
                    throw $e;
                }

                // The challenge was already consumed by the read above, so the
                // retry cannot be recorded. Answer the outage rather than a
                // plain rejection, which would imply the code was the problem.
                return $this->cacheUnavailableResponse();
            }
        }

        return response()->json(['message' => 'Invalid code.'], 422);
    }

    /**
     * The one response for an unavailable cache or lock backend.
     *
     * 503, not 500: the request is well formed and the failure is temporary
     * infrastructure, not a client mistake or a programming error. No token,
     * session or audit success is produced, and only a fixed message and a fixed
     * category are logged — never the exception text, its trace, the cache
     * contents, the challenge or a code (SEC-P3-13A).
     */
    private function cacheUnavailableResponse(): JsonResponse
    {
        Log::warning('MFA challenge verification unavailable: cache store failure.', [
            'failure_category' => 'mfa_challenge_cache_unavailable',
        ]);

        return response()->json([
            'message' => 'Sign-in is temporarily unavailable. Please try again shortly.',
        ], 503);
    }

    /**
     * Whether the challenge's account generation is still current.
     *
     * Returns null when the cache backend failed, so the caller can answer the
     * controlled 503 instead of treating an outage as an invalid challenge.
     * Store failures are translated; anything else is re-thrown.
     */
    private function challengeEpochMatches(int $userId, mixed $challengeEpoch): ?bool
    {
        try {
            return MfaChallengeKey::epochMatches($userId, $challengeEpoch);
        } catch (Throwable $e) {
            if (! MfaChallengeKey::isCacheStoreFailure($e)) {
                throw $e;
            }

            return null;
        }
    }

    /**
     * Rotate an account's challenge generation before committing an MFA state
     * change, failing closed on a cache-store outage (SEC-RECOVER-MFA-06).
     *
     * Returns null when the rotation succeeded, or a controlled 503 response
     * when the cache backend failed. Non-store exceptions are re-thrown rather
     * than disguised as an outage.
     */
    private function invalidateChallengeEpoch(User $user): ?JsonResponse
    {
        try {
            MfaChallengeKey::invalidateEpoch($user->id);

            return null;
        } catch (Throwable $e) {
            if (! MfaChallengeKey::isCacheStoreFailure($e)) {
                throw $e;
            }

            Log::warning('MFA challenge generation could not be rotated.', [
                'failure_category' => 'mfa_challenge_epoch_unavailable',
            ]);

            return response()->json([
                'message' => 'Service temporarily unavailable. Please try again shortly.',
            ], 503);
        }
    }

    /**
     * The user ID from a consumed challenge payload, as an integer or null.
     * The cache value is untrusted input from the store's point of view, so it
     * is only used when it is numeric.
     */
    private function userIdFromChallenge(array $challengeData): ?int
    {
        $userId = $challengeData['user_id'] ?? null;

        return is_numeric($userId) ? (int) $userId : null;
    }

    /**
     * Generate recovery codes for a user.
     */
    private function generateRecoveryCodes(User $user): array
    {
        $codes = [];
        $hashedCodes = [];

        for ($i = 0; $i < 10; $i++) {
            // Generate a cryptographically random recovery code
            $code = strtoupper(Str::random(4) . '-' . Str::random(4));
            $codes[] = $code;
            $hashedCodes[] = [
                'user_id' => $user->id,
                'code_hash' => Hash::make($code),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        MfaRecoveryCode::insert($hashedCodes);

        return $codes;
    }
}
