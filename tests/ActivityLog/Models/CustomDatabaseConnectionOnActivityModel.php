<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Activity;
use Hypervel\Database\Eloquent\Attributes\Connection;

#[Connection('custom_connection_name')]
class CustomDatabaseConnectionOnActivityModel extends Activity
{
}
