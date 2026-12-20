<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Laravel Queues
    |--------------------------------------------------------------------------
    |
    | Enable this option to process jobs dispatched by a Laravel application.
    | All queue connections in this application will use Laravel's payload
    | identifiers, worker signals, and lock keys.
    |
    */

    'queue' => (bool) env('LARAVEL_BRIDGE_QUEUE', false),
];
