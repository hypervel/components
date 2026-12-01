<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Enums;

enum ActivityEvent: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Deleted = 'deleted';
    case Restored = 'restored';
    case Retrieved = 'retrieved';
}
