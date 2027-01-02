<?php

use App\Support\TrustedProxyConfig;

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Reverse Proxies
    |--------------------------------------------------------------------------
    |
    | Exact IP addresses or narrow CIDR ranges permitted to supply forwarded
    | client headers (e.g. Caddy's static address on the `itfss_ingress`
    | network). Leave unset/empty for direct local development without a proxy.
    | Wildcards (`*`, `0.0.0.0/0`, `::/0`, `REMOTE_ADDR`) are refused.
    |
    */

    'proxies' => TrustedProxyConfig::parse(env('TRUSTED_PROXIES')),

];
