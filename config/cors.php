<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_filter(explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://localhost:5174,http://127.0.0.1:5173,http://127.0.0.1:5174,http://172.20.10.10:5173,http://172.20.10.10:5174'))),

    // The mobile app (iOS: capacitor://localhost, Android: https://localhost) is always allowed.
    'allowed_origins_patterns' => ['#^capacitor://localhost$#', '#^https://localhost$#'],

    'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'Accept', 'Origin', 'X-Visitor-Id'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,
];
