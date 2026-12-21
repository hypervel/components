<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Query;

use InvalidArgumentException;

readonly class InsertOptions
{
    /**
     * Capture insert policy independently of general query settings.
     */
    protected function __construct(
        public ?string $deduplicationToken = null,
        public bool $synchronous = false,
        public bool $mapsAsPairs = false,
        public bool $nullAsDefault = false,
        public bool $skipUnknownFields = false,
    ) {
    }

    /**
     * Create options for an awaited asynchronous insert.
     */
    public static function make(): self
    {
        return new self;
    }

    /**
     * Identify one logical insert for deduplication and replay-safe retry.
     */
    public function deduplicated(string $token): self
    {
        if ($token === '') {
            throw new InvalidArgumentException('An insert deduplication token must not be empty.');
        }

        return new self(
            $token,
            $this->synchronous,
            $this->mapsAsPairs,
            $this->nullAsDefault,
            $this->skipUnknownFields,
        );
    }

    /**
     * Select synchronous execution instead of awaited asynchronous buffering.
     */
    public function synchronous(bool $enabled = true): self
    {
        return new self(
            $this->deduplicationToken,
            $enabled,
            $this->mapsAsPairs,
            $this->nullAsDefault,
            $this->skipUnknownFields,
        );
    }

    /**
     * Encode every MapValue as ordered key-value pairs for this insert.
     */
    public function mapsAsPairs(bool $enabled = true): self
    {
        return new self(
            $this->deduplicationToken,
            $this->synchronous,
            $enabled,
            $this->nullAsDefault,
            $this->skipUnknownFields,
        );
    }

    /**
     * Allow null input to use defaults for non-nullable columns.
     */
    public function nullAsDefault(bool $enabled = true): self
    {
        return new self(
            $this->deduplicationToken,
            $this->synchronous,
            $this->mapsAsPairs,
            $enabled,
            $this->skipUnknownFields,
        );
    }

    /**
     * Allow input fields that are absent from the destination schema.
     */
    public function skipUnknownFields(bool $enabled = true): self
    {
        return new self(
            $this->deduplicationToken,
            $this->synchronous,
            $this->mapsAsPairs,
            $this->nullAsDefault,
            $enabled,
        );
    }
}
