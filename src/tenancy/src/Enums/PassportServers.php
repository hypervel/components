<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Enums;

enum PassportServers: string
{
    case Shared = 'shared';
    case Tenant = 'tenant';
}
