<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Fixtures\Models;

use Hypervel\Tests\Database\Fixtures\Enums\IntegerStatus;

class EnumKeySearchableModel extends SearchableModel
{
    protected array $casts = ['id' => IntegerStatus::class];
}
