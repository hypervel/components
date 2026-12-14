<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use Closure;
use Hypervel\ClickHouse\Client\Transport;
use InvalidArgumentException;

use function array_replace;

readonly class QueryOptions
{
    /**
     * Capture options belonging to a single query.
     *
     * @param array<string, bool|float|int|string> $settings
     * @param null|Closure(Progress): void $progress
     * @param list<ExternalTable> $externalTables
     */
    protected function __construct(
        public array $settings = [],
        public ?string $queryId = null,
        public ?int $timeout = null,
        public ?Closure $progress = null,
        public bool $retryOnConnectionLoss = true,
        public array $externalTables = [],
        public bool $allowStreamLikeDirectSelect = false,
        public bool $compressUploads = true,
    ) {
    }

    /**
     * Create query options without overriding connection defaults.
     */
    public static function make(): self
    {
        static $defaults = new self;

        return $defaults;
    }

    /**
     * Determine whether no request-specific overrides have been supplied.
     */
    public function isEmpty(): bool
    {
        return $this->settings === [] && $this->queryId === null && $this->timeout === null
            && $this->progress === null && $this->retryOnConnectionLoss
            && $this->externalTables === [] && ! $this->allowStreamLikeDirectSelect && $this->compressUploads;
    }

    /**
     * Merge settings into a new query options value.
     *
     * @param array<string, bool|float|int|string> $settings
     */
    public function settings(array $settings): self
    {
        Transport::validateSettings($settings);

        return new self(
            array_replace($this->settings, $settings),
            $this->queryId,
            $this->timeout,
            $this->progress,
            $this->retryOnConnectionLoss,
            $this->externalTables,
            $this->allowStreamLikeDirectSelect,
            $this->compressUploads,
        );
    }

    /**
     * Set the query ID, or allow execution to generate one.
     */
    public function queryId(?string $queryId): self
    {
        return new self(
            $this->settings,
            $queryId,
            $this->timeout,
            $this->progress,
            $this->retryOnConnectionLoss,
            $this->externalTables,
            $this->allowStreamLikeDirectSelect,
            $this->compressUploads,
        );
    }

    /**
     * Set the execution timeout in seconds, or restore the connection default.
     */
    public function timeout(?int $seconds): self
    {
        if ($seconds !== null && $seconds <= 0) {
            throw new InvalidArgumentException('Timeout must be greater than zero.');
        }

        return new self(
            $this->settings,
            $this->queryId,
            $seconds,
            $this->progress,
            $this->retryOnConnectionLoss,
            $this->externalTables,
            $this->allowStreamLikeDirectSelect,
            $this->compressUploads,
        );
    }

    /**
     * Set a progress callback to run in the consuming coroutine.
     *
     * @param null|callable(Progress): void $callback
     */
    public function onProgress(?callable $callback): self
    {
        return new self(
            $this->settings,
            $this->queryId,
            $this->timeout,
            $callback === null ? null : Closure::fromCallable($callback),
            $this->retryOnConnectionLoss,
            $this->externalTables,
            $this->allowStreamLikeDirectSelect,
            $this->compressUploads,
        );
    }

    /**
     * Enable or disable the connection-loss retry for replay-safe reads.
     */
    public function retryOnConnectionLoss(bool $enabled = true): self
    {
        return new self(
            $this->settings,
            $this->queryId,
            $this->timeout,
            $this->progress,
            $enabled,
            $this->externalTables,
            $this->allowStreamLikeDirectSelect,
            $this->compressUploads,
        );
    }

    /**
     * Attach an external table without preparing its source.
     */
    public function externalTable(ExternalTable $table): self
    {
        return new self(
            $this->settings,
            $this->queryId,
            $this->timeout,
            $this->progress,
            $this->retryOnConnectionLoss,
            [...$this->externalTables, $table],
            $this->allowStreamLikeDirectSelect,
            $this->compressUploads,
        );
    }

    /**
     * Allow reads that can consume messages from stream-like engines.
     */
    public function allowStreamLikeDirectSelect(bool $enabled = true): self
    {
        return new self(
            $this->settings,
            $this->queryId,
            $this->timeout,
            $this->progress,
            $this->retryOnConnectionLoss,
            $this->externalTables,
            $enabled,
            $this->compressUploads,
        );
    }

    /**
     * Enable or disable automatic compression of large request bodies.
     */
    public function compressUploads(bool $enabled = true): self
    {
        return new self(
            $this->settings,
            $this->queryId,
            $this->timeout,
            $this->progress,
            $this->retryOnConnectionLoss,
            $this->externalTables,
            $this->allowStreamLikeDirectSelect,
            $enabled,
        );
    }
}
