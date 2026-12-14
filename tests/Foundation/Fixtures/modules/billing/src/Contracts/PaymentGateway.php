<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Billing\Contracts;

interface PaymentGateway
{
    /**
     * Charge the given amount in cents.
     */
    public function charge(int $amount): bool;
}
