<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (CORS) Configuration
|--------------------------------------------------------------------------
|
| Production is a strict allow-list: only the deployed frontends below may
| call the API. Local development additionally accepts any localhost origin
| (any port, http or https) and any request header so front-end developers
| can run their dev server on whatever port they like.
|
| To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
|
*/

$isProduction = env('APP_ENV', 'production') === 'production';

$productionOrigins = [
    'http://localhost:5173',
    'http://localhost:5174',
    'https://v6.travimobile.com',
    'https://v.travimobile.com',
    'https://v1.travimobile.com',
    'https://travimobile.com',
    'https://ntem.com.ng',
    'https://dev.travimobile.com',
    'https://api.dev.travimobile.com',
    'https://admin.dev.travimobile.com',
    'https://staging.travimobile.com',
    'https://api.staging.travimobile.com',
    'https://admin.staging.travimobile.com',
    'https://www.travimobile.com',
    'https://route.manager.travimobile.com',
    'https://admin.travimobile.com',
    'https://npis.ng',
    'https://www.npis.ng',
    'https://passenger.ntem.ng',
    'https://agent.ntem.ng',
    'https://transit.ntem.ng',
    'https://superadmin.ntem.ng',
    'https://command.ntem.ng',
];

// Deployed dev/staging frontends; allowed everywhere except production.
$deployedEnvironmentOrigins = [
    'https://dev.travimobile.com',
    'https://api.dev.travimobile.com',
    'https://admin.dev.travimobile.com',
    'https://staging.travimobile.com',
    'https://api.staging.travimobile.com',
    'https://admin.staging.travimobile.com',
];

return [

    'paths' => ['*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'OPTIONS', 'DELETE'],

    'allowed_origins' => $isProduction
        ? $productionOrigins
        : [...$productionOrigins, ...$deployedEnvironmentOrigins],

    /*
     * Development only: accept any localhost / 127.0.0.1 / [::1] origin,
     * on any port. Production keeps an empty pattern list.
     */
    'allowed_origins_patterns' => $isProduction
        ? []
        : ['/^https?:\/\/(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/'],

    'allowed_headers' => $isProduction
        ? ['Origin', 'Content-Type', 'X-Auth-Token', 'Cookie', 'Authorization', 'X-Tvm-Auth', 'Idempotency-Key']
        : ['*'],

    'exposed_headers' => ['X-Request-Id'],

    'max_age' => 0,

    'supports_credentials' => true,
];
