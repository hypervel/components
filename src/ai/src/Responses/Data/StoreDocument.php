<?php

declare(strict_types=1);

namespace Hypervel\Ai\Responses\Data;

use Hypervel\Ai\Enums\StoreDocumentStatus;
use Hypervel\Contracts\Support\Arrayable;
use JsonSerializable;

final readonly class StoreDocument implements Arrayable, JsonSerializable
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public ?string $fileId = null,
        public ?StoreDocumentStatus $status = null,
        public array $metadata = [],
    ) {
    }

    /**
     * Determine if the provider has finished processing the document.
     */
    public function completed(): bool
    {
        return $this->status === StoreDocumentStatus::Completed;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'file_id' => $this->fileId,
            'status' => $this->status?->value,
            'metadata' => $this->metadata,
        ];
    }

    /**
     * Get the JSON serializable representation of the instance.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
