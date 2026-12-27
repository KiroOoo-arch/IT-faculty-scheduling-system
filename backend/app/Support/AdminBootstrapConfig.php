<?php

namespace App\Support;

use RuntimeException;

/**
 * Fail-closed credential resolver for initial administrator bootstrapping
 * (SEC-DEPLOY-VAL-01 Phase 3A).
 *
 * Eliminates the legacy universal seeded password (`password`). Any non-test
 * environment must supply an explicit `ADMIN_INITIAL_PASSWORD` meeting minimum
 * strength checks before creating a new administrator account. No credential
 * value is ever returned in exception messages or logged.
 */
final class AdminBootstrapConfig
{
    public const MIN_PASSWORD_LENGTH = 12;

    public const DEFAULT_EMAIL = 'admin@example.com';

    /** Disallowed universal/placeholder passwords (checked case-insensitively). */
    private const FORBIDDEN_PASSWORDS = [
        'password',
        'password123',
        'password1234',
        'admin',
        'admin123',
        'admin1234567',
        'changeme',
        'changeme1234',
        '123456789012',
    ];

    /**
     * Resolve the administrator email for initial bootstrap.
     */
    public static function resolveInitialEmail(?string $configuredEmail): string
    {
        $email = trim((string) $configuredEmail);

        if ($email === '') {
            return self::DEFAULT_EMAIL;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException(
                'ADMIN_INITIAL_EMAIL is not a valid email address.'
            );
        }

        return $email;
    }

    /**
     * Resolve the initial administrator password for creating a new admin row.
     *
     * Rules:
     * - If `ADMIN_INITIAL_PASSWORD` is supplied, validate it is non-empty,
     *   meets minimum length (outside `testing`), and is not a forbidden
     *   universal/placeholder password.
     * - If `ADMIN_INITIAL_PASSWORD` is absent/empty:
     *   - In `testing` ONLY, generate a fresh cryptographically random
     *     ephemeral password so automated test suites calling DatabaseSeeder
     *     continue working without any hardcoded/universal credential.
     *   - In all other environments (`production`, `staging`, `local`, etc.),
     *     fail closed with a clear, non-secret RuntimeException.
     */
    public static function resolveInitialPassword(?string $configuredPassword, string $appEnv): string
    {
        $env = strtolower(trim($appEnv));
        $provided = $configuredPassword !== null ? $configuredPassword : '';

        if (trim($provided) === '') {
            if ($env === 'testing') {
                return bin2hex(random_bytes(16));
            }

            throw new RuntimeException(
                'ADMIN_INITIAL_PASSWORD must be explicitly configured before creating the initial administrator account.'
            );
        }

        $normalized = strtolower(trim($provided));
        if (in_array($normalized, self::FORBIDDEN_PASSWORDS, true)) {
            throw new RuntimeException(
                'ADMIN_INITIAL_PASSWORD uses a disallowed default or placeholder password. Supply a unique secret.'
            );
        }

        if ($env !== 'testing' && strlen($provided) < self::MIN_PASSWORD_LENGTH) {
            throw new RuntimeException(
                sprintf(
                    'ADMIN_INITIAL_PASSWORD must be at least %d characters long.',
                    self::MIN_PASSWORD_LENGTH
                )
            );
        }

        return $provided;
    }
}
