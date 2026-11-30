<?php

declare(strict_types=1);

use Hypervel\Cache\TagMode;

return [
    'mode' => TagMode::All,
    'mode_value' => 'any',
    'name' => 'Hypervel',
    'label' => 'Typed',
    'port' => 3306,
    'ratio' => 1.5,
    'debug' => (bool) env('APP_DEBUG', false),
    'hosts' => ['primary', 'replica'],
    'either' => PHP_OS_FAMILY === 'Windows' ? 3306 : '/tmp/mysql.sock',
    'nullable' => null,
    'optional_label' => env('USE_LABEL') ? 'Hypervel' : null,
    'environment' => env('UNKNOWN_CONFIG_VALUE'),
];
