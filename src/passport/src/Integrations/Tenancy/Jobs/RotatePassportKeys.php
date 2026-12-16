<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Jobs;

use Hypervel\Contracts\Queue\ShouldBeUnique;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Foundation\Queue\Queueable;
use Hypervel\Passport\KeyGenerator;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Tenancy\Contracts\TenantRequired;

class RotatePassportKeys implements ShouldQueue, ShouldBeUnique, TenantRequired
{
    use Queueable;

    /**
     * Create a rotation delivery for one tenant's key set.
     */
    public function __construct(
        public string $tenantKey,
        public int $length = KeyGenerator::DEFAULT_LENGTH,
    ) {
    }

    /**
     * Identify the tenant whose rotation is queued.
     */
    public function uniqueId(): string
    {
        return $this->tenantKey;
    }

    /**
     * Recheck current rotation policy before generating a replacement.
     */
    public function handle(SigningKeyRepository $keys): void
    {
        $keys->rotateDueKeys($this->length);
    }
}
