<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Enums;

enum PurgeStrategy: string
{
    case Raw = 'raw';
    case ViaModel = 'via_model';
}
