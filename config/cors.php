<?php

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => [env('FRONTEND_URL', 'http://localhost:3000')],
    'allowed_origins_patterns' => [
        '#^https://(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+vercel\.app$#i',
        '#^https://(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)*ntglobaltechnologiessolutions\.co\.ke$#i',
    ],
    'allowed_headers' => ['*'],
];
