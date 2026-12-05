<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Models;

use Hypervel\Notifications\DatabaseNotification;
use Hypervel\Tenancy\Concerns\TenantScoped;

class TenantNotification extends DatabaseNotification
{
    use TenantScoped;
}
