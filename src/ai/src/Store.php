<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use ArgumentCountError;
use Closure;
use Hypervel\Ai\Contracts\Files\HasProviderId;
use Hypervel\Ai\Contracts\Files\StorableFile;
use Hypervel\Ai\Contracts\Providers\FileProvider;
use Hypervel\Ai\Contracts\Providers\StoreProvider;
use Hypervel\Ai\Files\LocalDocument;
use Hypervel\Ai\Files\ProviderDocument;
use Hypervel\Ai\Responses\Data\StoreDocument;
use Hypervel\Ai\Responses\Data\StoreFileCounts;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\LazyCollection;
use LogicException;

use function func_num_args;
use function is_string;
use function method_exists;

class Store
{
    /**
     * Create a new store instance.
     */
    public function __construct(
        protected StoreProvider $provider,
        public readonly string $id,
        public readonly ?string $name,
        public readonly StoreFileCounts $fileCounts,
        public readonly bool $ready,
    ) {
    }

    /**
     * Add a file to the store.
     *
     * @param array<string, mixed> $metadata
     */
    public function add(
        StorableFile|UploadedFile|HasProviderId|string $file,
        array $metadata = [],
    ): StoreDocument {
        if ($file instanceof UploadedFile) {
            $file = LocalDocument::fromUploadedFile($file);
        }

        $originalFile = $file;

        if ($file instanceof StorableFile) {
            $file = $this->storeFile($file);
        }

        if (Ai::storesAreFaked()) {
            Ai::recordFileAddition($this->id, $file instanceof HasProviderId ? $file->id() : $file, $originalFile);
        }

        return $this->provider->addFileToStore($this->id, is_string($file) ? new ProviderDocument($file) : $file, $metadata);
    }

    /**
     * List the documents in the store, fetching further pages as the collection is iterated.
     *
     * @return LazyCollection<int, StoreDocument>
     */
    public function documents(): LazyCollection
    {
        // Custom drivers may provide listing without declaring Hypervel's capability interface.
        if (! method_exists($this->provider, 'listStoreFiles')) {
            throw new LogicException("Provider [{$this->provider->name()}] does not support listing store files.");
        }

        return $this->provider->listStoreFiles($this->id);
    }

    /**
     * Store the given file with the provider.
     */
    protected function storeFile(StorableFile $file): HasProviderId
    {
        return $this->fakeableFileProvider()->putFile($file);
    }

    /**
     * Get the file provider, using a fake gateway if files are faked.
     */
    protected function fakeableFileProvider(): FileProvider
    {
        // Resolving the captured provider by name again can select different credentials.
        return ($gateway = Ai::fakeFileGateway()) !== null
            ? (clone $this->provider)->useFileGateway($gateway)
            : $this->provider;
    }

    public function remove(StoreDocument|string $documentId): void
    {
        if (func_num_args() > 1) {
            throw new ArgumentCountError('Use removeAndDeleteFile() to delete the source file too.');
        }

        $this->provider->removeFileFromStore($this->id, $documentId);
    }

    public function removeAndDeleteFile(StoreDocument $document): void
    {
        if ($document->fileId === null || $document->fileId === '') {
            throw new LogicException("The provider did not return the document's source file ID. Delete the file separately.");
        }

        $this->remove($document);
        $this->fakeableFileProvider()->deleteFile($document->fileId);
    }

    /**
     * Refresh the store from the provider.
     */
    public function refresh(): self
    {
        return $this->provider->getStore($this->id);
    }

    /**
     * Delete the store from the provider.
     */
    public function delete(): void
    {
        $this->provider->deleteStore($this->id);
    }

    /**
     * Assert that a file was added to the store.
     */
    public function assertAdded(Closure|string $fileId): self
    {
        Ai::assertFileAddedToStore($this->fileAssertionCallback($fileId));

        return $this;
    }

    /**
     * Assert that a file was not added to the store.
     */
    public function assertNotAdded(Closure|string $fileId): self
    {
        Ai::assertFileNotAddedToStore($this->fileAssertionCallback($fileId));

        return $this;
    }

    /**
     * Assert that a document was removed from the store.
     */
    public function assertRemoved(Closure|string $documentId): self
    {
        Ai::assertFileRemovedFromStore($this->fileAssertionCallback($documentId));

        return $this;
    }

    /**
     * Assert that a document was not removed from the store.
     */
    public function assertNotRemoved(Closure|string $documentId): self
    {
        Ai::assertFileNotRemovedFromStore($this->fileAssertionCallback($documentId));

        return $this;
    }

    /**
     * Get a callback for matching file assertions on this store.
     */
    protected function fileAssertionCallback(Closure|string $fileId): Closure
    {
        if ($fileId instanceof Closure) {
            return fn (string $storeId, StorableFile|HasProviderId|string $file): bool => $storeId === $this->id && $fileId($file);
        }

        return fn (string $storeId, StorableFile|HasProviderId|string $file, ?string $recordedFileId = null): bool => $storeId === $this->id && $this->fileIdMatches($recordedFileId ?? $file, $fileId);
    }

    /**
     * Determine if the given file matches the expected file ID.
     */
    protected function fileIdMatches(
        StorableFile|HasProviderId|string $file,
        string $expectedFileId,
    ): bool {
        $actualFileId = $file instanceof HasProviderId ? $file->id() : $file;

        return is_string($actualFileId) && ($actualFileId === $expectedFileId || $actualFileId === Files::fakeId($expectedFileId));
    }
}
