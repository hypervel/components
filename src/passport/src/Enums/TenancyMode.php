<?php

declare(strict_types=1);

namespace Hypervel\Passport\Enums;

enum TenancyMode: string
{
    case Shared = 'shared';
    case Tenant = 'tenant';
}
