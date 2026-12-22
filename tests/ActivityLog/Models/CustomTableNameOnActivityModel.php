<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Activity;

class CustomTableNameOnActivityModel extends Activity
{
    protected ?string $table = 'custom_table_name';
}
