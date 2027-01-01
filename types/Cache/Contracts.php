<?php

declare(strict_types=1);

use Hypervel\Contracts\Cache\Factory;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Support\Facades\Cache;

use function PHPStan\Testing\assertType;

enum CacheContractTypeFixtureKey: string
{
    case Alpha = 'alpha';
}

function assertCacheContractTypes(
    Factory $factory,
    Repository $repository,
    Store $store,
    Lock $lock,
    ?int $nullableInt,
): void {
    // Lock conditional generic returns.
    assertType('bool', $lock->get());
    assertType('42|false', $lock->get(static fn (): int => 42));
    assertType('true', $lock->block(5));
    assertType("'ok'", $lock->block(5, static fn (): string => 'ok'));

    // Repository generic methods through the contract.
    assertType('1', $repository->staleWhileRevalidate('key', 10, 20, 5, static fn (): int => 1));
    assertType('int|null', $repository->staleWhileRevalidateNullable('key', 10, 20, 5, static fn (): ?int => $nullableInt));
    assertType("'ok'", $repository->withoutOverlapping('key', static fn (): string => 'ok', lockFor: 5));

    // Repository and Store array/iterable parameters accept valid mixed/numeric-keyed inputs.
    assertType('array<mixed>', $repository->getMany(['first' => CacheContractTypeFixtureKey::Alpha, 'beta']));
    $repository->many(['alpha', CacheContractTypeFixtureKey::Alpha, 'beta' => 123]);
    $store->many(['alpha', 'beta']);
    $repository->get(['alpha', 'beta' => 123]);
    $repository->has(['alpha', 'beta' => null]);
    $repository->putMany([1 => 'a', 'beta' => 2], 60);
    assertType('bool', $repository->tryPutMany([1 => 'a', 'beta' => 2], ttl: null));
    $repository->forgetMany(['alpha', CacheContractTypeFixtureKey::Alpha]);
    $store->putMany([1 => 'a', 'beta' => 2], 60);

    // Contract-level memo, lock, and tags access without concrete casts.
    $factory->memo()->supportsLocks();
    assertType('7|false', $factory->store()->lock('job', 10)->get(static fn (): int => 7));
    $repository->put('user:1', 'value', 60, tags: ['users', CacheContractTypeFixtureKey::Alpha]);
    $repository->invalidateTags(['users']);
    Cache::store()->restoreLock('job', 'owner')->release();
}
