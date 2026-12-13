<?php

declare(strict_types=1);

namespace Modules\Billing\Models;

use Hypervel\Database\Eloquent\Attributes\Table;
use Hypervel\Database\Eloquent\Attributes\Unguarded;
use Hypervel\Database\Eloquent\Model;

#[Table('billing_invoices')]
#[Unguarded]
class Invoice extends Model
{
}
