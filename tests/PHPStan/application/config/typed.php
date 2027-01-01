<?php

declare(strict_types=1);

use Hypervel\Redis\RedisSerializer;

return [
    'mode' => RedisSerializer::None,
    'mode_value' => 'php',
    'name' => 'Hypervel',
    'label' => 'Typed',
    'port' => 3306,
    'ratio' => 1.5,
    'debug' => filter_var(env('APP_DEBUG', false), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
        ?? throw new InvalidArgumentException('APP_DEBUG must be a boolean.'),
    'hosts' => ['primary', 'replica'],
    'either' => PHP_OS_FAMILY === 'Windows' ? 3306 : '/tmp/mysql.sock',
    'nullable' => null,
    'optional_label' => env('USE_LABEL') ? 'Hypervel' : null,
    'environment' => env('UNKNOWN_CONFIG_VALUE'),
];
