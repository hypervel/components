<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Contracts;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;

interface TenantExternalStateCleaner
{
    public const string TAG = 'tenancy.external-state-cleaners';

    /**
     * Validate the cleaner's configuration without changing external state.
     */
    public function validate(): void;

    /**
     * Advance one bounded, idempotent external-state cleanup pass.
     *
     * Return an incomplete result after making progress that requires another
     * pass, or a blocked result when no progress was possible. Throw only when
     * automatic purge should stop, such as for invalid cleaner configuration.
     */
    public function clean(Model&Tenant $tenant): TenantExternalStateCleanupResult;
}
