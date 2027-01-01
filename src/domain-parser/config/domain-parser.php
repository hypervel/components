<?php

declare(strict_types=1);

use Hypervel\Support\Number;

return [
    /*
    |--------------------------------------------------------------------------
    | Resource Reload Checks
    |--------------------------------------------------------------------------
    |
    | Long-running workers periodically check whether the managed domain data
    | has changed on disk. This value controls the interval in seconds. Zero
    | checks on every lookup.
    |
    */

    'reload_check_seconds' => Number::tryParseNonNegativeInteger(env('DOMAIN_PARSER_RELOAD_CHECK_SECONDS', 300))
        ?? throw new InvalidArgumentException('DOMAIN_PARSER_RELOAD_CHECK_SECONDS must be a non-negative integer.'),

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
        'enabled' => filter_var(env('DOMAIN_PARSER_UPDATES_ENABLED', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            ?? throw new InvalidArgumentException('DOMAIN_PARSER_UPDATES_ENABLED must be a boolean.'),
        'schedule' => env('DOMAIN_PARSER_UPDATES_SCHEDULE', '17 4 * * *'),
    ],
];
