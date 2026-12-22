<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Activity;
use UnitEnum;

class CustomDatabaseConnectionOnActivityModel extends Activity
{
    protected UnitEnum|string|null $connection = 'custom_connection_name';
}
