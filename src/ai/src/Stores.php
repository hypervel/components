<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Closure;
use DateInterval;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Gateway\FakeStoreGateway;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;

use function md5;

class Stores
{
    /**
     * Get a vector store by its ID.
     */
    public static function get(string $storeId, Provider|Lab|string|null $provider = null): Store
    {
        return Ai::fakeableStoreProvider($provider instanceof Lab ? $provider->value : $provider)->getStore($storeId);
    }

    /**
     * Create a new vector store.
     *
     * @param array<array-key, string>|Collection<array-key, string> $fileIds
     */
    public static function create(
        string $name,
        ?string $description = null,
        Collection|array $fileIds = [],
        ?DateInterval $expiresWhenIdleFor = null,
        Provider|Lab|string|null $provider = null
    ): Store {
        return Ai::fakeableStoreProvider($provider instanceof Lab ? $provider->value : $provider)->createStore(
            $name,
            $description,
            Collection::make($fileIds),
            $expiresWhenIdleFor
        );
    }

    /**
     * Delete a vector store.
     */
    public static function delete(string $storeId, Provider|Lab|string|null $provider = null): bool
    {
        return Ai::fakeableStoreProvider($provider instanceof Lab ? $provider->value : $provider)->deleteStore($storeId);
    }

    /**
     * Fake store operations.
     *
     * The fake gateway is shared across requests in the worker.
     *
     * @param array<int, null|Closure|Store|string>|Closure $responses
     */
    #[TestsOnly]
    public static function fake(Closure|array $responses = [], bool $files = true): FakeStoreGateway
    {
        if ($files) {
            Files::fake();
        }

        return Ai::fakeStores($responses);
    }

    /**
     * Get the fake store ID for a given store name.
     */
    public static function fakeId(string $for): string
    {
        return 'fake_store_' . md5($for);
    }

    /**
     * Assert that a vector store was created by name.
     */
    public static function assertCreated(Closure|string $callback): void
    {
        Ai::assertStoreCreated($callback);
    }

    /**
     * Assert that a vector store was not created.
     */
    public static function assertNotCreated(Closure|string $callback): void
    {
        Ai::assertStoreNotCreated($callback);
    }

    /**
     * Assert that no vector stores were created.
     */
    public static function assertNothingCreated(): void
    {
        Ai::assertNoStoresCreated();
    }

    /**
     * Assert that a vector store was deleted.
     */
    public static function assertDeleted(Closure|string $callback): void
    {
        Ai::assertStoreDeleted($callback);
    }

    /**
     * Assert that a vector store was not deleted.
     */
    public static function assertNotDeleted(Closure|string $callback): void
    {
        Ai::assertStoreNotDeleted($callback);
    }

    /**
     * Assert that no vector stores were deleted.
     */
    public static function assertNothingDeleted(): void
    {
        Ai::assertNoStoresDeleted();
    }

    /**
     * Determine if store operations are faked.
     */
    public static function isFaked(): bool
    {
        return Ai::storesAreFaked();
    }
}
