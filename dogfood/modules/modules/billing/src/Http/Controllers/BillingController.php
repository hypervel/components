<?php

declare(strict_types=1);

namespace Modules\Billing\Http\Controllers;

use Hypervel\Support\Facades\Config;
use Modules\Blog\Contracts\PostSummary;

class BillingController
{
    public function index(): string
    {
        return PostSummary::label() . ':' . Config::string('billing.currency');
    }
}
