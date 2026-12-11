<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default ClickHouse Connection
    |--------------------------------------------------------------------------
    |
    | Here you may choose the database connection used by the ClickHouse facade
    | when no connection is specified. Configure its connection details in
    | your application's database configuration file.
    |
    */

    'default' => env('CLICKHOUSE_CONNECTION', 'clickhouse'),
];
