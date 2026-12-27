<?php

declare(strict_types=1);

use Hypervel\Foundation\Bootstrap\RegisterProviders;
use Hypervel\Tests\PHPStan\Fixtures\PackageMigrations\AnalysisServiceProvider;

RegisterProviders::merge([AnalysisServiceProvider::class]);
