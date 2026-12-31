<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Fail-closed parser for `TRUSTED_PROXIES`.
 *
 * Only explicit IPv4/IPv6 literals or non-zero CIDR ranges are accepted so
 * production deployments behind Caddy can never silently trust arbitrary
 * `X-Forwarded-*` headers via `*`, `**`, `0.0.0.0/0`, `::/0`, or `REMOTE_ADDR`.
 */
final class TrustedProxyConfig
{
    private const FORBIDDEN_TOKENS = ['*', '**', '0.0.0.0/0', '::/0', 'REMOTE_ADDR'];

    /**
     * @return list<string>|null Null when unset/blank (direct local development).
     *
     * @throws InvalidArgumentException when any entry is invalid or overly broad.
     */
    public static function parse(?string $raw): ?array
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $proxies = [];

        foreach (explode(',', $raw) as $entry) {
            $token = trim($entry);

            if ($token === '') {
                throw new InvalidArgumentException('TRUSTED_PROXIES must not contain empty entries.');
            }

            if (in_array(strtoupper($token), self::FORBIDDEN_TOKENS, true)) {
                throw new InvalidArgumentException(
                    'TRUSTED_PROXIES must specify exact proxy IP addresses or narrow CIDR ranges; wildcards are disallowed.'
                );
            }

            if (! self::isValidIpOrNarrowCidr($token)) {
                throw new InvalidArgumentException(
                    'TRUSTED_PROXIES contains an invalid IP address or CIDR range.'
                );
            }

            if (! in_array($token, $proxies, true)) {
                $proxies[] = $token;
            }
        }

        return $proxies;
    }

    private static function isValidIpOrNarrowCidr(string $value): bool
    {
        if (! str_contains($value, '/')) {
            return filter_var($value, FILTER_VALIDATE_IP) !== false;
        }

        $parts = explode('/', $value);
        if (count($parts) !== 2) {
            return false;
        }

        [$ip, $prefix] = $parts;
        if (! ctype_digit($prefix)) {
            return false;
        }

        $bits = (int) $prefix;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $bits >= 1 && $bits <= 32;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $bits >= 1 && $bits <= 128;
        }

        return false;
    }
}
