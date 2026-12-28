<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Coroutine\WorkerStateEnumCacheStore;

use Hypervel\Container\Attributes\Cache;
use Hypervel\Contracts\Cache\Repository;
use Hypervel\Http\Request;

// This file is left out of the Composer classmap, so PHPStan's process cannot autoload the enum.
enum CacheStore
{
    case reports;
}

function resolveServices(): void
{
    app(EnumStoreService::class);
    app(EnumStoreMemoService::class);
}

class EnumStoreService
{
    private ?Request $request = null;

    public function __construct(#[Cache(CacheStore::reports)] public Repository $cache)
    {
    }

    public function remember(Request $request): void
    {
        $this->request = $request;
    }
}

class EnumStoreMemoService
{
    private ?Request $request = null;

    public function __construct(#[Cache(CacheStore::reports, true)] public Repository $cache)
    {
    }

    public function remember(Request $request): void
    {
        $this->request = $request;
    }
}
