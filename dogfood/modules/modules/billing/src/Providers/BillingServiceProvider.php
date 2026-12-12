<?php

declare(strict_types=1);

namespace Modules\Billing\Providers;

use Hypervel\Support\ServiceProvider;

class BillingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        /** @var list<string> $order */
        $order = $this->app->bound('dogfood.boot_order') ? $this->app->make('dogfood.boot_order') : [];
        $order[] = 'billing';
        $this->app->instance('dogfood.boot_order', $order);
    }
}
