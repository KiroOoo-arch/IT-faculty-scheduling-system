<?php

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    // Explicit rather than '*': the credentialed SPA flow advertises only the
    // verbs and headers the API actually serves.
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => \App\Support\CorsOriginConfig::resolve(
        env('FRONTEND_URL'),
        (string) env('APP_ENV', 'production'),
    ),

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Accept',
        'Authorization',
        'Content-Type',
        'X-Requested-With',
        'X-XSRF-TOKEN',
        'X-CSRF-TOKEN',
    ],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
