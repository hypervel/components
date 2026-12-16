<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Jobs;

use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Passport\KeyGenerator;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Tenancy\Contracts\TenantRequired;
use Hypervel\Tenancy\TenancyManager;

class ProvisionPassportKeys implements ShouldQueue, TenantRequired
{
    use Queueable;

    /**
     * Create a signing-key provisioning job.
     */
    public function __construct(public int $length = KeyGenerator::DEFAULT_LENGTH)
    {
    }

    /**
     * Provision keys without exposing an unfinished import shell.
     */
    public function handle(SigningKeyRepository $keys, TenancyManager $tenancy): void
    {
        $tenancy->ensureTenantWriteAllowed(static::class);
        $keys->create($this->length);
    }
}
