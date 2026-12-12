<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Billing\Providers;

use Hypervel\Support\ServiceProvider;
use Hypervel\Tests\Foundation\Fixtures\Modules\Billing\Contracts\PaymentGateway;
use Hypervel\Tests\Foundation\Fixtures\Modules\Billing\Support\NullPaymentGateway;

class PaymentServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PaymentGateway::class, NullPaymentGateway::class);
    }
}
