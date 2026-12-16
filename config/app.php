<?php

declare(strict_types=1);

return [
    'name' => (string) env('APP_NAME', 'HudumaDesk'),
    'env' => (string) env('APP_ENV', 'production'),
    'debug' => (bool) env('APP_DEBUG', false),
    'url' => rtrim((string) env('APP_URL', 'http://localhost'), '/'),
    // Where the "User guide" link in the staff menu points. Empty hides it.
    'help_url' => (string) env('HELP_URL', 'https://github.com/alumasinde/ticket254/blob/main/docs/user-guide/README.md'),
    // The public /demo workspace. Off in production unless DEMO_ENABLED=true.
    'demo_enabled' => filter_var(
        env('DEMO_ENABLED', (string) env('APP_ENV', 'production') !== 'production'),
        FILTER_VALIDATE_BOOLEAN,
    ),
    'timezone' => 'UTC',
    'locale' => 'en',

    'middleware_aliases' => [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'guest' => \App\Http\Middleware\RequireGuest::class,
        'tenant' => \App\Http\Middleware\ResolveTenant::class,
        'csrf' => \App\Http\Middleware\VerifyCsrf::class,
        'throttle.login' => \App\Http\Middleware\ThrottleLogin::class,
        'platform' => \App\Http\Middleware\RequirePlatformAdmin::class,
        'json.client' => \App\Http\Middleware\RequireJsonClient::class,
    ],

    'log' => [
        'path' => BASE_PATH . '/storage/logs/app.log',
        'level' => (string) env('LOG_LEVEL', 'warning'),
    ],
];
