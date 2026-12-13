<?php

declare(strict_types=1);

namespace Modules\Billing\Contracts;

class BillingContract
{
    public static function currency(): string
    {
        return 'USD';
    }
}
