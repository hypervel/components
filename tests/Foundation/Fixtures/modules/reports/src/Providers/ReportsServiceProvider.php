<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Reports\Providers;

use Hypervel\Support\ServiceProvider;

class ReportsServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->instance('reports.registered', true);
    }
}
