<?php

namespace App\Support;

/**
 * Environment-aware CORS origin resolver.
 *
 * In `production`, allows strictly the explicitly configured HTTPS
 * `FRONTEND_URL` origin (rejecting wildcards and loopback/development origins)
 * and fails closed to an empty list when unset or invalid. Outside production,
 * retains the local Vite/dev origins so local and E2E browser flows remain
 * unchanged.
 */
final class CorsOriginConfig
{
    private const DEV_ORIGINS = [
        'http://127.0.0.1:5173',
        'http://localhost:5173',
        'http://localhost:3000',
    ];

    /**
     * @return list<string>
     */
    public static function resolve(?string $frontendUrl, string $appEnv): array
    {
        $env = strtolower(trim($appEnv));
        $normalized = self::normalizeOrigin($frontendUrl);

        if ($env === 'production') {
            if ($normalized === null || ! self::isAllowedProductionOrigin($normalized)) {
                return [];
            }

            return [$normalized];
        }

        $origins = [];
        $primary = $normalized ?? 'http://localhost:5173';
        if ($primary !== '*') {
            $origins[] = $primary;
        }

        foreach (self::DEV_ORIGINS as $devOrigin) {
            if (! in_array($devOrigin, $origins, true)) {
                $origins[] = $devOrigin;
            }
        }

        return $origins;
    }

    private static function normalizeOrigin(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = rtrim(trim($raw), '/');
        if ($trimmed === '' || $trimmed === '*') {
            return null;
        }

        return $trimmed;
    }

    private static function isAllowedProductionOrigin(string $origin): bool
    {
        if (str_contains($origin, '*')) {
            return false;
        }

        $parts = parse_url($origin);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        if (strtolower($parts['scheme']) !== 'https') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '::1') {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.')) {
            return false;
        }

        return true;
    }
}
