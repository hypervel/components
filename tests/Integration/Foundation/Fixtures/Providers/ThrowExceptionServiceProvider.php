<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Fixtures\Providers;

use Hypervel\Support\ServiceProvider;
use Hypervel\Tests\Integration\Foundation\Fixtures\Console\ThrowExceptionCommand;

class ThrowExceptionServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->commands([ThrowExceptionCommand::class]);
    }
}
