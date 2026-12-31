<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Structured audit records for authentication and MFA security events
 * (SEC-P3-03, Stage 2).
 *
 * Every record is a single log line with the fixed message `security_event` and
 * a context array built only from the fields listed in SAFE_CONTEXT_FIELDS, so
 * caller input can never add a key of its own choosing to a record. Event names,
 * outcomes, reasons and actions are fixed constants; free-form values are
 * stripped of control characters and truncated. Passwords, TOTP codes, MFA
 * secrets, recovery codes, challenge tokens, bearer tokens, session IDs,
 * cookies, CSRF tokens and raw e-mail addresses are never passed here.
 *
 * This is observation only: it changes no authentication decision and, because
 * every write is wrapped, a logging failure can never break the request that
 * produced it. There is no alerting, monitoring or retention control here, and
 * logging is best effort — a dropped record is not reported anywhere.
 */
final class SecurityAuditLog
{
    /** Record categories. */
    public const CATEGORY_AUTHENTICATION = 'authentication';

    public const CATEGORY_MFA = 'mfa';

    /** Authentication events. */
    public const LOGIN_FAILED = 'auth.login.failed';

    public const LOGIN_SUCCEEDED = 'auth.login.succeeded';

    public const LOGIN_ROLE_REJECTED = 'auth.login.role_rejected';

    public const LOGIN_THROTTLED = 'auth.login.throttled';

    /** MFA events. */
    public const MFA_CHALLENGE_ISSUED = 'auth.mfa.challenge_issued';

    public const MFA_FAILED = 'auth.mfa.failed';

    public const MFA_CHALLENGE_EXHAUSTED = 'auth.mfa.challenge_exhausted';

    public const MFA_THROTTLED = 'auth.mfa.throttled';

    public const MFA_SUCCEEDED = 'auth.mfa.succeeded';

    public const MFA_RECOVERY_CODE_USED = 'auth.mfa.recovery_code_used';

    public const MFA_ENROLLMENT_STARTED = 'auth.mfa.enrollment_started';

    public const MFA_ENROLLMENT_COMPLETED = 'auth.mfa.enrollment_completed';

    public const MFA_DISABLED = 'auth.mfa.disabled';

    public const MFA_RECOVERY_CODES_REGENERATED = 'auth.mfa.recovery_codes_regenerated';

    public const MFA_REAUTH_FAILED = 'auth.mfa.reauth_failed';

    /** Reauthentication events: an administrator confirming their own password. */
    public const REAUTH_FAILED = 'auth.reauth.failed';

    public const REAUTH_THROTTLED = 'auth.reauth.throttled';

    /** Log levels this helper will emit. */
    public const LEVEL_NOTICE = 'notice';

    public const LEVEL_WARNING = 'warning';

    /**
     * Context fields a record may carry. Anything else a caller passes is
     * dropped, which is what keeps an accidental `email`, `code` or `token`
     * from ever reaching the log.
     */
    private const SAFE_CONTEXT_FIELDS = [
        'outcome',
        'reason',
        'action',
        'method',
        'user_id',
        'account_ref',
        'source_ip',
    ];

    private const LEVELS = ['info', 'notice', 'warning', 'error'];

    private const MAX_VALUE_LENGTH = 64;

    /**
     * Write one audit record.
     *
     * `$context` is filtered to SAFE_CONTEXT_FIELDS; `$request` contributes only
     * the client address. The write is best effort: any failure is swallowed so
     * that logging can never change the response the client receives.
     */
    public static function record(
        string $event,
        string $category,
        array $context = [],
        ?Request $request = null,
        string $level = self::LEVEL_NOTICE,
    ): void {
        try {
            $payload = [
                'security_event' => self::clean($event),
                'category' => self::clean($category),
            ];

            foreach ($context as $field => $value) {
                if (! in_array($field, self::SAFE_CONTEXT_FIELDS, true) || $value === null) {
                    continue;
                }

                $payload[$field] = is_int($value) ? $value : self::clean((string) $value);
            }

            if ($request !== null && ! isset($payload['source_ip'])) {
                $ip = $request->ip();

                if (is_string($ip) && $ip !== '') {
                    $payload['source_ip'] = self::clean($ip);
                }
            }

            Log::log(
                in_array($level, self::LEVELS, true) ? $level : self::LEVEL_NOTICE,
                'security_event',
                $payload,
            );
        } catch (Throwable) {
            // Best effort only. An unavailable log backend must not surface to
            // the client or alter the authentication decision already made.
        }
    }

    /**
     * Correlation reference for a submitted e-mail address.
     *
     * This is an HMAC-SHA256 digest keyed with the application key, exactly as
     * Stage 1 keys its counters, and is truncated to 128 bits. It lets two
     * failure records for the same address be correlated without the log
     * containing the address, and it is not the cache key the throttling
     * counters use.
     */
    public static function accountRef(string $email): string
    {
        return substr(
            hash_hmac(
                'sha256',
                'security_audit|login|'.AccountThrottle::normalizeEmail($email),
                (string) config('app.key'),
            ),
            0,
            32,
        );
    }

    /**
     * Constrain one string value: strip anything outside printable ASCII (so no
     * newline, carriage return or control character can forge a log line) and
     * cap the length.
     */
    private static function clean(string $value): string
    {
        $printable = preg_replace('/[^\x20-\x7E]/', '', $value) ?? '';

        return mb_substr($printable, 0, self::MAX_VALUE_LENGTH);
    }
}
