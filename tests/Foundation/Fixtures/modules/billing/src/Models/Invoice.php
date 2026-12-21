<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Fixtures\Modules\Billing\Models;

use Hypervel\Database\Eloquent\Model;

class Invoice extends Model
{
    protected ?string $table = 'billing_invoices';

    protected array $guarded = [];
}
