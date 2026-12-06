<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Enums;

enum ResolverResultType: string
{
    case NotApplicable = 'not_applicable';
    case Resolved = 'resolved';
    case Invalid = 'invalid';
}
