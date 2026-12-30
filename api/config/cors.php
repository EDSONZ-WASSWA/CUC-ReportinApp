<?php

/*
 * Cross-origin requests (Laravel's defaults), with one addition for phase 10 (L269.3): browsers may
 * read the `X-Request-Id` answer header, so the web app can show it as "Reference" when it is
 * served from another origin than the API (deploy/build-package.sh --api-url).
 */
return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['*'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['X-Request-Id'],

    'max_age' => 0,

    'supports_credentials' => false,
];
