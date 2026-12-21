<?php

declare(strict_types=1);

namespace Hypervel\Ai\Concerns;

use Closure;
use DateInterval;
use Hypervel\Ai\Contracts\Files\HasProviderId;
use Hypervel\Ai\Contracts\Files\StorableFile;
use Hypervel\Ai\Files;
use Hypervel\Ai\Gateway\FakeStoreGateway;
use Hypervel\Ai\Store;
use Hypervel\Ai\Stores;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use PHPUnit\Framework\Assert as PHPUnit;

use function is_string;

trait InteractsWithFakeStores
{
    /**
     * The fake store gateway instance.
     */
    protected ?FakeStoreGateway $fakeStoreGateway = null;

    /**
     * All of the recorded store creations.
     *
     * @var list<array{name: string, description: ?string, fileIds: null|Collection<array-key, string>, expiresWhenIdleFor: ?DateInterval}>
     */
    protected array $recordedStoreCreations = [];

    /**
     * All of the recorded store deletions.
     *
     * @var list<string>
     */
    protected array $recordedStoreDeletions = [];

    /**
     * All of the recorded file additions.
     *
     * @var list<array{storeId: string, fileId: string, file: HasProviderId|StorableFile|string|UploadedFile}>
     */
    protected array $recordedFileAdditions = [];

    /**
     * All of the recorded file removals.
     *
     * @var list<array{storeId: string, fileId: string}>
     */
    protected array $recordedFileRemovals = [];

    /**
     * Fake store operations.
     *
     * On the shared manager, the fake gateway affects every request.
     *
     * @param array<int, null|Closure|Store|string>|Closure $responses
     */
    #[TestsOnly(whenShared: true)]
    public function fakeStores(Closure|array $responses = []): FakeStoreGateway
    {
        return $this->fakeStoreGateway = new FakeStoreGateway($responses);
    }

    /**
     * Record a store creation.
     *
     * Recorded creations remain on the worker-shared manager.
     *
     * @param null|Collection<array-key, string> $fileIds
     */
    #[TestsOnly(whenShared: true)]
    public function recordStoreCreation(
        string $name,
        ?string $description = null,
        ?Collection $fileIds = null,
        ?DateInterval $expiresWhenIdleFor = null,
    ): self {
        $this->recordedStoreCreations[] = [
            'name' => $name,
            'description' => $description,
            'fileIds' => $fileIds,
            'expiresWhenIdleFor' => $expiresWhenIdleFor,
        ];

        return $this;
    }

    /**
     * Record a store deletion.
     *
     * Recorded deletions remain on the worker-shared manager.
     */
    #[TestsOnly(whenShared: true)]
    public function recordStoreDeletion(string $storeId): self
    {
        $this->recordedStoreDeletions[] = $storeId;

        return $this;
    }

    /**
     * Record a file addition to a store.
     *
     * Recorded additions remain on the worker-shared manager.
     */
    #[TestsOnly(whenShared: true)]
    public function recordFileAddition(
        string $storeId,
        string $fileId,
        StorableFile|UploadedFile|HasProviderId|string $file,
    ): self {
        $this->recordedFileAdditions[] = [
            'storeId' => $storeId,
            'fileId' => $fileId,
            'file' => $file,
        ];

        return $this;
    }

    /**
     * Record a file removal from a store.
     *
     * Recorded removals remain on the worker-shared manager.
     */
    #[TestsOnly(whenShared: true)]
    public function recordFileRemoval(string $storeId, string $fileId): self
    {
        $this->recordedFileRemovals[] = [
            'storeId' => $storeId,
            'fileId' => $fileId,
        ];

        return $this;
    }

    /**
     * Assert that a store was created matching a given truth test.
     */
    public function assertStoreCreated(Closure|string $callback): self
    {
        if (is_string($callback)) {
            $name = $callback;
            $callback = fn (string $actualName): bool => $actualName === $name;
        }

        PHPUnit::assertTrue(
            (new Collection($this->recordedStoreCreations))->contains(fn (array $creation): mixed => $callback(
                $creation['name'],
                $creation['description'],
                $creation['fileIds'],
                $creation['expiresWhenIdleFor'],
            )),
            'An expected store creation was not recorded.'
        );

        return $this;
    }

    /**
     * Assert that a store was not created matching a given truth test.
     */
    public function assertStoreNotCreated(Closure|string $callback): self
    {
        if (is_string($callback)) {
            $name = $callback;
            $callback = fn (string $actualName): bool => $actualName === $name;
        }

        PHPUnit::assertTrue(
            (new Collection($this->recordedStoreCreations))->doesntContain(fn (array $creation): mixed => $callback(
                $creation['name'],
                $creation['description'],
                $creation['fileIds'],
                $creation['expiresWhenIdleFor'],
            )),
            'An unexpected store creation was recorded.'
        );

        return $this;
    }

    /**
     * Assert that no stores were created.
     */
    public function assertNoStoresCreated(): self
    {
        PHPUnit::assertEmpty(
            $this->recordedStoreCreations,
            'Unexpected store creations were recorded.'
        );

        return $this;
    }

    /**
     * Assert that a store was deleted matching a given truth test.
     */
    public function assertStoreDeleted(Closure|string $callback): self
    {
        if (is_string($callback)) {
            $storeId = $callback;
            $callback = fn (string $id): bool => $id === $storeId;
        }

        PHPUnit::assertTrue(
            (new Collection($this->recordedStoreDeletions))->contains(fn (string $id): mixed => $callback($id)),
            'An expected store deletion was not recorded.'
        );

        return $this;
    }

    /**
     * Assert that a store was not deleted matching a given truth test.
     */
    public function assertStoreNotDeleted(Closure|string $callback): self
    {
        if (is_string($callback)) {
            $storeId = $callback;
            $callback = fn (string $id): bool => $id === $storeId;
        }

        PHPUnit::assertTrue(
            (new Collection($this->recordedStoreDeletions))->doesntContain(fn (string $id): mixed => $callback($id)),
            'An unexpected store deletion was recorded.'
        );

        return $this;
    }

    /**
     * Assert that no stores were deleted.
     */
    public function assertNoStoresDeleted(): self
    {
        PHPUnit::assertEmpty(
            $this->recordedStoreDeletions,
            'Unexpected store deletions were recorded.'
        );

        return $this;
    }

    /**
     * Assert that a file was added to a store matching a given truth test.
     */
    public function assertFileAddedToStore(Closure|string $storeId, ?string $fileId = null): self
    {
        $callback = $this->fileMatchingCallback($storeId, $fileId);

        PHPUnit::assertTrue(
            (new Collection($this->recordedFileAdditions))->contains(fn (array $addition): mixed => $callback($addition['storeId'], $addition['file'], $addition['fileId'])),
            'An expected file addition was not recorded.'
        );

        return $this;
    }

    /**
     * Assert that a file was not added to a store matching a given truth test.
     */
    public function assertFileNotAddedToStore(Closure|string $storeId, ?string $fileId = null): self
    {
        $callback = $this->fileMatchingCallback($storeId, $fileId);

        PHPUnit::assertTrue(
            (new Collection($this->recordedFileAdditions))->doesntContain(fn (array $addition): mixed => $callback($addition['storeId'], $addition['file'], $addition['fileId'])),
            'An unexpected file addition was recorded.'
        );

        return $this;
    }

    /**
     * Assert that a file was removed from a store matching a given truth test.
     */
    public function assertFileRemovedFromStore(Closure|string $storeId, ?string $fileId = null): self
    {
        $callback = $this->fileMatchingCallback($storeId, $fileId);

        PHPUnit::assertTrue(
            (new Collection($this->recordedFileRemovals))->contains(fn (array $removal): mixed => $callback($removal['storeId'], $removal['fileId'])),
            'An expected file removal was not recorded.'
        );

        return $this;
    }

    /**
     * Assert that a file was not removed from a store matching a given truth test.
     */
    public function assertFileNotRemovedFromStore(Closure|string $storeId, ?string $fileId = null): self
    {
        $callback = $this->fileMatchingCallback($storeId, $fileId);

        PHPUnit::assertTrue(
            (new Collection($this->recordedFileRemovals))->doesntContain(fn (array $removal): mixed => $callback($removal['storeId'], $removal['fileId'])),
            'An unexpected file removal was recorded.'
        );

        return $this;
    }

    /**
     * Get a callback for matching store and file IDs.
     */
    protected function fileMatchingCallback(Closure|string $storeId, ?string $fileId): Closure
    {
        if ($storeId instanceof Closure) {
            return $storeId;
        }

        return fn (string $actualStoreId, StorableFile|UploadedFile|HasProviderId|string $file, ?string $recordedFileId = null): bool => ($actualStoreId === $storeId || $actualStoreId === Stores::fakeId($storeId))
            && $this->fileIdMatches($recordedFileId ?? $file, $fileId);
    }

    /**
     * Determine if the given file matches the expected file ID.
     */
    protected function fileIdMatches(StorableFile|UploadedFile|HasProviderId|string $file, ?string $expectedFileId): bool
    {
        if ($expectedFileId === null) {
            return true;
        }

        $actualFileId = $file instanceof HasProviderId ? $file->id() : $file;

        return is_string($actualFileId) && ($actualFileId === $expectedFileId || $actualFileId === Files::fakeId($expectedFileId));
    }

    /**
     * Determine if store operations are faked.
     *
     * @phpstan-assert-if-true FakeStoreGateway $this->fakeStoreGateway()
     */
    public function storesAreFaked(): bool
    {
        return $this->fakeStoreGateway !== null;
    }

    /**
     * Get the fake store gateway.
     */
    public function fakeStoreGateway(): ?FakeStoreGateway
    {
        return $this->fakeStoreGateway;
    }
}
