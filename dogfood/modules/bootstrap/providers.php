<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Hypervel\Testing\TestingServiceProvider;

return [
    TestingServiceProvider::class,
    AppServiceProvider::class,
];
