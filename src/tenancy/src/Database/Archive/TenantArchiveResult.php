<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use InvalidArgumentException;

final readonly class TenantArchiveResult
{
    /**
     * Describe the progress of one participant.
     *
     * @param array<string, mixed> $metadata
     */
    private function __construct(public bool $completed, public bool $blocked, public array $metadata = [])
    {
    }

    /**
     * Finish the operation, optionally summarizing the entire exported dataset.
     *
     * @param array<string, mixed> $metadata
     */
    public static function complete(array $metadata = []): self
    {
        if ($metadata !== [] && ! TenantArchiveDatasetChunk::isMap($metadata)) {
            throw new InvalidArgumentException('Dataset completion metadata must round-trip as a JSON map.');
        }

        return new self(true, false, $metadata);
    }

    /**
     * Report durable progress with work remaining.
     */
    public static function incomplete(): self
    {
        return new self(false, false);
    }

    /**
     * Wait for an external condition before retrying.
     */
    public static function blocked(): self
    {
        return new self(false, true);
    }
}
