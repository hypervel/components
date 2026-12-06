<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Activity;
use Hypervel\Database\Eloquent\Attributes\Table;

#[Table('custom_table_name')]
class CustomTableNameOnActivityModel extends Activity
{
}
