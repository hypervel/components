<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

final readonly class TenantDomainRebaseResult
{
    /**
     * Create a platform-domain rebase result.
     *
     * @param list<array{domain: string, error: string}> $collisionSamples
     * @param list<array{domain: string, error: string}> $failureSamples
     */
    public function __construct(
        public int $examined,
        public int $changed,
        public int $collisions,
        public int $failures,
        public ?string $cursor,
        public array $collisionSamples,
        public array $failureSamples,
    ) {
    }
}
