<?php

declare(strict_types=1);

namespace Hypervel\Tenancy;

final readonly class TenantExternalStateCleanupResult
{
    /**
     * Create an external-state cleanup result.
     *
     * @param null|array<string, mixed> $cursor
     */
    private function __construct(
        public bool $completed,
        public bool $blocked,
        public ?array $cursor = null,
    ) {
    }

    /**
     * Report that no external tenant state remains.
     */
    public static function complete(): self
    {
        return new self(
            completed: true,
            blocked: false,
        );
    }

    /**
     * Request another bounded cleanup delivery.
     *
     * @param null|array<string, mixed> $cursor
     */
    public static function incomplete(?array $cursor = null): self
    {
        return new self(
            completed: false,
            blocked: false,
            cursor: $cursor,
        );
    }

    /**
     * Report that cleanup remains but this pass made no progress.
     */
    public static function blocked(): self
    {
        return new self(
            completed: false,
            blocked: true,
        );
    }
}
