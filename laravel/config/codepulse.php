<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Extension key
    |--------------------------------------------------------------------------
    |
    | Create this in your Code Pulse portal under Extensions. It is shown exactly
    | once. Keep it in .env — never commit it, and never paste it on a command
    | line, where it would land in your shell history.
    |
    */

    'key' => env('CODEPULSE_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Code Pulse host
    |--------------------------------------------------------------------------
    */

    'url' => env('CODEPULSE_URL', 'https://project-estimate.code-pulse.ai'),

    /*
    |--------------------------------------------------------------------------
    | Project name
    |--------------------------------------------------------------------------
    |
    | How this application appears in Code Pulse. Defaults to your APP_NAME.
    |
    */

    'project' => env('CODEPULSE_PROJECT', env('APP_NAME', 'laravel')),

    /*
    |--------------------------------------------------------------------------
    | What to scan
    |--------------------------------------------------------------------------
    |
    | Paths relative to base_path(). The default is the application's own source:
    | `storage`, `public` and `vendor` are left out because they are generated,
    | user-supplied or third-party. Use ['.'] to offer the whole project (the
    | deny rules below still apply).
    |
    */

    'paths' => [
        'app',
        'bootstrap/app.php',
        'config',
        'database',
        'routes',
        'resources',
        'tests',
        'artisan',
        'composer.json',
        'package.json',
    ],

    /*
    |--------------------------------------------------------------------------
    | Extra exclusions
    |--------------------------------------------------------------------------
    |
    | .gitignore syntax, applied on top of the built-in rules and your project's
    | own .gitignore.
    |
    */

    'exclude' => [
        // 'resources/js/vendor/',
        // '*.min.js',
    ],

    /*
    |--------------------------------------------------------------------------
    | Honour the project's .gitignore
    |--------------------------------------------------------------------------
    */

    'use_gitignore' => true,

    /*
    |--------------------------------------------------------------------------
    | When the project exceeds a scan's limits
    |--------------------------------------------------------------------------
    |
    | 'fail'     stop and say which directories are largest (the default)
    | 'truncate' upload as much as fits, and list what was left out
    |
    */

    'on_limit' => env('CODEPULSE_ON_LIMIT', 'fail'),

    /*
    |--------------------------------------------------------------------------
    | HTTP timeout, in seconds, for the upload
    |--------------------------------------------------------------------------
    */

    'timeout' => (int) env('CODEPULSE_TIMEOUT', 180),

];
