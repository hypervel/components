<?php

declare(strict_types=1);

return [
    'disks' => [
        'tenant-local' => [
            'driver' => 'local',
            'root' => storage_path('app/tenants'),
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
        ],

        'tenant' => [
            'driver' => 'tenant',
            'disk' => 'tenant-local',
        ],
    ],
];
