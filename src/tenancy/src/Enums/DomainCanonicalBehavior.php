<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Enums;

enum DomainCanonicalBehavior: string
{
    case Serve = 'serve';
    case Redirect = 'redirect';
}
