<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful' => (function (): array {
        $configuredAppUrl = env('APP_URL');
        $applicationUrl = is_string($configuredAppUrl) && trim($configuredAppUrl) !== ''
            ? trim($configuredAppUrl)
            : 'http://localhost';

        $parsedHost = parse_url($applicationUrl, PHP_URL_HOST);
        $parsedPort = parse_url($applicationUrl, PHP_URL_PORT);

        if (is_string($parsedHost) && $parsedHost !== '') {
            $normalizedHost = strtolower($parsedHost);
            $applicationHostWithPort = ($parsedPort !== null && $parsedPort !== false)
                ? $normalizedHost.':'.$parsedPort
                : $normalizedHost;
        } else {
            $applicationHostWithPort = 'localhost';
        }

        $configuredDomains = env(
            'SANCTUM_STATEFUL_DOMAINS',
            'localhost,localhost:3000,localhost:5173,127.0.0.1,127.0.0.1:5173,127.0.0.1:8000,::1',
        );

        $domains = array_map(
            static fn (string $domain): string => trim($domain),
            explode(',', is_string($configuredDomains) ? $configuredDomains : ''),
        );

        // The application's own host always belongs here, even when the
        // environment overrides the list: a first-party sign-in served from
        // the API origin must still be stateful.
        $domains[] = $applicationHostWithPort;

        return array_values(array_unique(array_filter(
            $domains,
            static fn (string $domain): bool => $domain !== '',
        )));
    })(),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is trying to authenticate a request. If none of these guards
    | are able to authenticate the request, Sanctum will use the bearer
    | token that's present on an incoming request for authentication.
    |
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. This will override any values set in the token's
    | "expires_at" attribute, but first-party sessions are not affected.
    |
    */

    'expiration' => env('SANCTUM_EXPIRATION', 1440),

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Sanctum can prefix new tokens in order to take advantage of numerous
    | security scanning initiatives maintained by open source platforms
    | that notify developers if they commit tokens into repositories.
    |
    | See: https://docs.github.com/en/code-security/secret-scanning/about-secret-scanning
    |
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
