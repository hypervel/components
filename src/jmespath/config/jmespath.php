<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Expression Limits
    |--------------------------------------------------------------------------
    |
    | These limits apply when an expression is compiled without limits of its
    | own. They bound the bytes of the expression and of each literal, the
    | number of nodes in the parsed expression, and how deeply it nests.
    |
    */

    'limits' => [
        'bytes' => 16_384,
        'nodes' => 512,
        'depth' => 32,
    ],

    /*
    |--------------------------------------------------------------------------
    | Work Units
    |--------------------------------------------------------------------------
    |
    | Each search may spend this many work units unless it is given its own
    | budget. A unit is roughly one step of work, such as visiting a node or
    | producing an array element. The result's size is bounded by it too.
    |
    */

    'work_units' => 250_000,

    /*
    |--------------------------------------------------------------------------
    | Expression Cache
    |--------------------------------------------------------------------------
    |
    | Each worker keeps recently used compiled expressions in memory, up to
    | about this many bytes, and discards the least recently used ones to
    | make room for new ones. Set this value to 0 to disable the cache.
    |
    */

    'cache' => [
        'bytes' => 16_777_216,
    ],
];
