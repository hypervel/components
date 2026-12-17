<?php

declare(strict_types=1);

namespace Hypervel\Scout;

use Hypervel\Contracts\Support\Arrayable;

/**
 * @implements Arrayable<array<string, mixed>>
 */
final readonly class ScopedSearchKey implements Arrayable
{
    /**
     * Create a direct-search credential response.
     *
     * @param non-empty-list<string> $indexes
     * @param array<string, mixed> $configuration
     */
    public function __construct(
        public string $driver,
        public string $credential,
        public int $expiresAt,
        public array $indexes,
        public array $configuration = [],
    ) {
    }

    /**
     * Return the response-ready credential data.
     *
     * @return array{
     *     driver: string,
     *     credential: string,
     *     expires_at: int,
     *     indexes: non-empty-list<string>,
     *     configuration: array<string, mixed>
     * }
     */
    public function toArray(): array
    {
        return [
            'driver' => $this->driver,
            'credential' => $this->credential,
            'expires_at' => $this->expiresAt,
            'indexes' => $this->indexes,
            'configuration' => $this->configuration,
        ];
    }
}
