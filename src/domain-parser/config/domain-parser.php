<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Resource Reload Checks
    |--------------------------------------------------------------------------
    |
    | Long-running workers periodically check whether the managed domain data
    | has changed on disk. This value controls the interval in seconds.
    |
    */

    'reload_check_seconds' => (int) env(
        'DOMAIN_PARSER_RELOAD_CHECK_SECONDS',
        300,
    ),

    /*
    |--------------------------------------------------------------------------
    | Resource Updates
    |--------------------------------------------------------------------------
    |
    | Run the scheduler on each node to update its local domain data. Disable
    | scheduled updates if you run domain-parser:update yourself.
    |
    */

    'updates' => [
        'enabled' => (bool) env('DOMAIN_PARSER_UPDATES_ENABLED', true),
        'schedule' => env('DOMAIN_PARSER_UPDATES_SCHEDULE', '17 4 * * *'),
    ],
];
