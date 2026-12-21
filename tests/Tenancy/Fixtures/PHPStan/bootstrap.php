<?php

declare(strict_types=1);

use Hypervel\Foundation\Bootstrap\RegisterProviders;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tests\Tenancy\Fixtures\PHPStan\AnalysisServiceProvider;

// Root discovery leaves Tenancy disabled. Register Tenancy and load optional
// tenant migrations so static analysis validates the combined stock models.
RegisterProviders::merge([TenancyServiceProvider::class, AnalysisServiceProvider::class]);
