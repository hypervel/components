<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Models\Activity;

class ActivityWithoutUpdatedAt extends Activity
{
    public const ?string UPDATED_AT = null;
}
