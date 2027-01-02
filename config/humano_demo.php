<?php

return [
    'cpanel' => [
        'host' => env('DEMO_CPANEL_HOST', 'huginn.revisionalpha.cloud'),
        'username' => env('DEMO_CPANEL_USER', 'democpanel'),
        'password' => env('DEMO_CPANEL_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Demo team API token
    |--------------------------------------------------------------------------
    |
    | Stable Demo team token restored by DemoApiTokenSeeder. The same token
    | authenticates MCP, team REST APIs, and communications. Keep the value
    | in .env so deploys and reseeds do not rotate it.
    |
    | DEMO_MCP_TOKEN is read as a fallback for existing environments.
    |
    */

    'api_token_name' => 'Demo API',

    'api_token' => env('DEMO_API_TOKEN', env('DEMO_MCP_TOKEN', '')),
];
