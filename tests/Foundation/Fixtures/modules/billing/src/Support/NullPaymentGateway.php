<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Billing\Support;

use Hypervel\Tests\Foundation\Fixtures\Modules\Billing\Contracts\PaymentGateway;

class NullPaymentGateway implements PaymentGateway
{
    /**
     * Charge the given amount in cents.
     */
    public function charge(int $amount): bool
    {
        return true;
    }
}
