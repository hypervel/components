<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Enums;

enum StringBackedEnum: string
{
    case Published = 'published';
    case Draft = 'draft';
}
