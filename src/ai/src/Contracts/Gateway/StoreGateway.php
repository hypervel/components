<?php

declare(strict_types=1);

namespace Hypervel\Ai\Contracts\Gateway;

use DateInterval;
use Hypervel\Ai\Contracts\Providers\StoreProvider;
use Hypervel\Ai\Responses\Data\StoreDocument;
use Hypervel\Ai\Store;
use Hypervel\Support\Collection;

interface StoreGateway
{
    /**
     * Get a vector store by its ID.
     */
    public function getStore(
        StoreProvider $provider,
        string $storeId,
    ): Store;

    /**
     * Create a new vector store.
     *
     * @param null|Collection<array-key, string> $fileIds
     */
    public function createStore(
        StoreProvider $provider,
        string $name,
        ?string $description = null,
        ?Collection $fileIds = null,
        ?DateInterval $expiresWhenIdleFor = null,
    ): Store;

    /**
     * Add a file to a vector store.
     *
     * @param array<string, mixed> $metadata
     */
    public function addFile(
        StoreProvider $provider,
        string $storeId,
        string $fileId,
        array $metadata = [],
    ): StoreDocument;

    /**
     * Remove a file from a vector store.
     */
    public function removeFile(
        StoreProvider $provider,
        string $storeId,
        string $documentId,
    ): void;

    /**
     * Delete a vector store by its ID.
     */
    public function deleteStore(
        StoreProvider $provider,
        string $storeId,
    ): void;
}
