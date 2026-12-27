<?php

namespace App\Support;

use App\Exceptions\UnsafeAiEngineUrl;

/**
 * Transport policy for the Laravel → AI engine hop.
 *
 * Every engine request carries the shared-secret bearer token (H3), and the
 * token protects the API, not the wire. A plaintext `http://` URL to any host
 * other than the local machine would therefore put that secret on a network the
 * engine was never designed to be reachable from. The engine's own launcher
 * (`ai-engine/run.py`, H4) only ever binds loopback, and this policy is the
 * caller-side half of the same invariant:
 *
 *   - `http://` is permitted only for a loopback destination;
 *   - `https://` is permitted for a remote destination (the HTTP client keeps
 *     certificate verification on);
 *   - anything malformed, ambiguous or credential-bearing is refused.
 *
 * `resolve()` runs inside App\Services\AiEngineClient before the request is
 * built, so an invalid configuration fails closed and no token is transmitted.
 * Error messages describe the rule, never the configured value.
 */
final class AiEngineTransportPolicy
{
    public const DEFAULT_URL = 'http://127.0.0.1:8001';

    /** The only schemes the engine can legitimately be reached over. */
    private const ALLOWED_SCHEMES = ['http', 'https'];

    /** Host names that unambiguously mean this machine, as the launcher means it. */
    private const LOOPBACK_HOSTNAMES = ['localhost'];

    /** The canonical IPv6 loopback, used to compare a packed address. */
    private const IPV6_LOOPBACK = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\1";

    /**
     * Validate the configured base URL and return it in canonical form.
     *
     * The canonical form has a lowercase scheme and host, an optional explicit
     * port, any path prefix without a trailing slash, and no userinfo, query
     * string or fragment.
     *
     * @throws UnsafeAiEngineUrl when the URL is not a permitted engine endpoint.
     */
    public static function resolve(string $configuredUrl): string
    {
        $raw = trim($configuredUrl);

        if ($raw === '') {
            throw new UnsafeAiEngineUrl(
                'The AI engine URL is not configured. '
                .'Set AI_ENGINE_URL to '.self::DEFAULT_URL.' or an https endpoint.'
            );
        }

        // Whitespace, control characters and backslashes make a URL mean
        // different things to different parsers; refuse rather than guess.
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $raw) === 1) {
            throw new UnsafeAiEngineUrl(
                'The AI engine URL contains whitespace, control characters or backslashes.'
            );
        }

        if (str_starts_with($raw, '//')) {
            throw new UnsafeAiEngineUrl(
                'The AI engine URL must include an explicit http or https scheme.'
            );
        }

        try {
            $parts = parse_url($raw);
        } catch (\ValueError) {
            $parts = false;
        }

        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeAiEngineUrl(
                'The AI engine URL is not an absolute URL with a scheme and host.'
            );
        }

        $scheme = strtolower($parts['scheme']);

        if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            throw new UnsafeAiEngineUrl('The AI engine URL must use http or https.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeAiEngineUrl(
                'The AI engine URL must not embed a username or password.'
            );
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new UnsafeAiEngineUrl(
                'The AI engine URL must not contain a query string or fragment.'
            );
        }

        $host = strtolower($parts['host']);

        if ($host === '') {
            throw new UnsafeAiEngineUrl('The AI engine URL is missing a host.');
        }

        // A trailing dot is a different name to some resolvers and the same to
        // others. That ambiguity is not worth allowing on a trusted hop.
        if (str_ends_with($host, '.')) {
            throw new UnsafeAiEngineUrl('The AI engine URL host must not end with a dot.');
        }

        // Bracketed IPv6 literal, or a plain DNS name / IPv4 literal. Anything
        // else (percent-encoding, an empty label, an unexpected delimiter) is
        // refused instead of being normalised into something else.
        $isIpv6Literal = str_starts_with($host, '[') && str_ends_with($host, ']');

        if (!$isIpv6Literal && preg_match('/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/', $host) !== 1) {
            throw new UnsafeAiEngineUrl(
                'The AI engine URL host is not a valid hostname or IP address.'
            );
        }

        if ($isIpv6Literal && @inet_pton(substr($host, 1, -1)) === false) {
            throw new UnsafeAiEngineUrl(
                'The AI engine URL host is not a valid hostname or IP address.'
            );
        }

        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            throw new UnsafeAiEngineUrl(
                'The AI engine URL port is outside the range 1-65535.'
            );
        }

        $path = $parts['path'] ?? '';

        if ($path !== '' && $path !== '/') {
            // Decode first so `%2e%2e` cannot smuggle a traversal segment past
            // the check. The original encoded path is what gets returned.
            foreach (explode('/', rawurldecode($path)) as $segment) {
                if ($segment === '.' || $segment === '..') {
                    throw new UnsafeAiEngineUrl(
                        'The AI engine URL path must not contain dot segments.'
                    );
                }
            }
        }

        if ($scheme === 'http' && !self::isLoopbackHost($host)) {
            throw new UnsafeAiEngineUrl(
                'A plaintext http AI engine URL is only permitted for a loopback host. '
                .'Use https for any other host: the bearer token is only as protected as the transport.'
            );
        }

        $authority = $host.(isset($parts['port']) ? ':'.$parts['port'] : '');

        return $scheme.'://'.$authority.rtrim($path, '/');
    }

    /**
     * Resolve the Guzzle/HTTP `verify` option for AI engine TLS verification
     * (SEC-DEPLOY-VAL-01 Phase 3B).
     *
     * Certificate and hostname verification are NEVER disabled (never returns
     * `false`). When `AI_ENGINE_CA_BUNDLE` is unset or empty, returns `true`
     * (system CA trust store). When set, verifies the path points to an
     * existing readable regular file so an internal CA bundle can be trusted
     * for `https://engine:8001`, failing closed if the bundle is missing or
     * unreadable.
     *
     * @return true|string
     *
     * @throws UnsafeAiEngineUrl when the configured CA bundle path is invalid or unreadable.
     */
    public static function resolveTlsVerifyOption(string $resolvedBaseUrl, ?string $configuredCaBundle): true|string
    {
        $caBundle = trim((string) $configuredCaBundle);

        if ($caBundle === '') {
            return true;
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $caBundle) === 1) {
            throw new UnsafeAiEngineUrl(
                'The AI engine CA bundle path contains invalid control characters.'
            );
        }

        if (! is_file($caBundle) || ! is_readable($caBundle)) {
            throw new UnsafeAiEngineUrl(
                'The configured AI engine CA bundle file does not exist or is not readable.'
            );
        }

        return $caBundle;
    }

    /**
     * Whether a host is this machine: `localhost`, any `127.0.0.0/8` literal, or `::1`.
     *
     * Only literal addresses and the reserved name are accepted. A name that
     * merely resolves to loopback today cannot be proven to do so behind a
     * different resolver, so it is not treated as loopback.
     */
    private static function isLoopbackHost(string $host): bool
    {
        if (in_array($host, self::LOOPBACK_HOSTNAMES, true)) {
            return true;
        }

        $bare = (str_starts_with($host, '[') && str_ends_with($host, ']'))
            ? substr($host, 1, -1)
            : $host;

        $packed = @inet_pton($bare);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            // The whole 127.0.0.0/8 block is loopback (RFC 1122).
            return str_starts_with($bare, '127.');
        }

        if (strlen($packed) === 16) {
            return $packed === self::IPV6_LOOPBACK;
        }

        return false;
    }
}
