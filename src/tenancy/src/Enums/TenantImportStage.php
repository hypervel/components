<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Enums;

enum TenantImportStage: string
{
    case Preflight = 'preflight';
    case Prepare = 'prepare';
    case Discard = 'discard';
    case Insert = 'insert';
    case Restore = 'restore';
    case Datasets = 'datasets';
    case Finalize = 'finalize';
}
