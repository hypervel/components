<?php

declare(strict_types=1);

namespace Hypervel\Ai\Providers\Concerns;

use DateInterval;
use Hypervel\Ai\Ai;
use Hypervel\Ai\Contracts\Files\HasProviderId;
use Hypervel\Ai\Events\AddingFileToStore;
use Hypervel\Ai\Events\AddingFileToStoreFailed;
use Hypervel\Ai\Events\CreatingStore;
use Hypervel\Ai\Events\CreatingStoreFailed;
use Hypervel\Ai\Events\FileAddedToStore;
use Hypervel\Ai\Events\FileRemovedFromStore;
use Hypervel\Ai\Events\RemovingFileFromStore;
use Hypervel\Ai\Events\RemovingFileFromStoreFailed;
use Hypervel\Ai\Events\StoreCreated;
use Hypervel\Ai\Events\StoreDeleted;
use Hypervel\Ai\Responses\Data\StoreDocument;
use Hypervel\Ai\Store;
use Hypervel\Support\Collection;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Str;
use LogicException;
use Throwable;

use function method_exists;

trait ManagesStores
{
    /**
     * Get a vector store by its ID.
     */
    public function getStore(string $storeId): Store
    {
        return $this->storeGateway()->getStore($this, $storeId);
    }

    /**
     * Create a new vector store.
     */
    public function createStore(
        string $name,
        ?string $description = null,
        ?Collection $fileIds = null,
        ?DateInterval $expiresWhenIdleFor = null,
    ): Store {
        $invocationId = (string) Str::uuid7();

        $fileIds ??= new Collection;

        if (Ai::storesAreFaked()) {
            Ai::recordStoreCreation($name, $description, $fileIds, $expiresWhenIdleFor);
        }

        if ($this->events->hasListeners(CreatingStore::class)) {
            $this->events->dispatch(new CreatingStore(
                $invocationId,
                $this,
                $name,
                $description,
                $fileIds,
                $expiresWhenIdleFor
            ));
        }

        return tap(
            $this->dispatchingFailure(
                fn () => $this->storeGateway()->createStore($this, $name, $description, $fileIds, $expiresWhenIdleFor),
                fn (Throwable $exception) => new CreatingStoreFailed($invocationId, $this, $name, $description, $fileIds, $expiresWhenIdleFor, $exception),
            ),
            function (Store $store) use ($invocationId, $name, $description, $fileIds, $expiresWhenIdleFor): void {
                if ($this->events->hasListeners(StoreCreated::class)) {
                    $this->events->dispatch(new StoreCreated(
                        $invocationId,
                        $this,
                        $name,
                        $description,
                        $fileIds,
                        $expiresWhenIdleFor,
                        $store,
                    ));
                }
            }
        );
    }

    /**
     * Add a file to a vector store.
     */
    public function addFileToStore(string $storeId, HasProviderId $file, array $metadata = []): string
    {
        $invocationId = (string) Str::uuid7();

        if ($this->events->hasListeners(AddingFileToStore::class)) {
            $this->events->dispatch(new AddingFileToStore(
                $invocationId,
                $this,
                $storeId,
                $file->id()
            ));
        }

        return tap(
            $this->dispatchingFailure(
                fn () => $this->storeGateway()->addFile($this, $storeId, $file->id(), $metadata),
                fn (Throwable $exception) => new AddingFileToStoreFailed($invocationId, $this, $storeId, $file->id(), $exception),
            ),
            function (string $documentId) use ($invocationId, $storeId, $file): void {
                if ($this->events->hasListeners(FileAddedToStore::class)) {
                    $this->events->dispatch(new FileAddedToStore(
                        $invocationId,
                        $this,
                        $storeId,
                        $file->id(),
                        $documentId,
                    ));
                }
            }
        );
    }

    /**
     * List the documents in a vector store.
     *
     * @return LazyCollection<int, StoreDocument>
     */
    public function listStoreFiles(string $storeId): LazyCollection
    {
        $gateway = $this->storeGateway();

        if (! method_exists($gateway, 'listFiles')) {
            throw new LogicException("Provider [{$this->name()}] does not support listing store files.");
        }

        return $gateway->listFiles($this, $storeId);
    }

    /**
     * Remove a file from a vector store.
     */
    public function removeFileFromStore(string $storeId, HasProviderId|string $documentId): bool
    {
        $invocationId = (string) Str::uuid7();

        $documentId = $documentId instanceof HasProviderId ? $documentId->id() : $documentId;

        if (Ai::storesAreFaked()) {
            Ai::recordFileRemoval($storeId, $documentId);
        }

        if ($this->events->hasListeners(RemovingFileFromStore::class)) {
            $this->events->dispatch(new RemovingFileFromStore(
                $invocationId,
                $this,
                $storeId,
                $documentId
            ));
        }

        return tap(
            $this->dispatchingFailure(
                fn () => $this->storeGateway()->removeFile($this, $storeId, $documentId),
                fn (Throwable $exception) => new RemovingFileFromStoreFailed($invocationId, $this, $storeId, $documentId, $exception),
            ),
            function () use ($invocationId, $storeId, $documentId): void {
                if ($this->events->hasListeners(FileRemovedFromStore::class)) {
                    $this->events->dispatch(new FileRemovedFromStore(
                        $invocationId,
                        $this,
                        $storeId,
                        $documentId,
                    ));
                }
            }
        );
    }

    /**
     * Delete a vector store by its ID.
     */
    public function deleteStore(string $storeId): bool
    {
        $invocationId = (string) Str::uuid7();

        if (Ai::storesAreFaked()) {
            Ai::recordStoreDeletion($storeId);
        }

        $result = $this->storeGateway()->deleteStore($this, $storeId);

        if ($this->events->hasListeners(StoreDeleted::class)) {
            $this->events->dispatch(new StoreDeleted(
                $invocationId,
                $this,
                $storeId,
            ));
        }

        return $result;
    }
}
