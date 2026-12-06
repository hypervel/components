<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Enums;

enum IntBackedEnum: int
{
    case Published = 1;
    case Draft = 0;
}
