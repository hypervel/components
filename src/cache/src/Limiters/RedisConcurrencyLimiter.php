<?php

declare(strict_types=1);

namespace Hypervel\Cache\Limiters;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Cache\RedisStore;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Redis\LuaScripts;
use Hypervel\Redis\RedisConnection;

use function array_map;
use function is_string;

/**
 * Redis-optimized concurrency limiter.
 */
class RedisConcurrencyLimiter extends ConcurrencyLimiter
{
    /**
     * Precomputed prefixed slot keys for Lua KEYS. Built once in the constructor.
     *
     * @var list<string>
     */
    protected array $prefixedSlots;

    /**
     * Create a new Redis-optimized concurrency limiter instance.
     */
    public function __construct(
        RedisStore $store,
        string $name,
        int $maxLocks,
        int $releaseAfter,
    ) {
        $connection = $store->lockConnection();

        $tagged = $connection->isCluster() && ! RedisConnection::hasHashTag($name)
            ? '{' . $name . '}'
            : $name;

        parent::__construct($store, $tagged, $maxLocks, $releaseAfter);

        $prefix = $store->getPrefix();
        $this->prefixedSlots = array_map(
            fn (string $slot): string => $prefix . $slot,
            $this->slots,
        );
    }

    /**
     * Atomically claim a free slot via a single Lua script.
     *
     * The script returns the unprefixed slot name because RedisStore::lock()
     * adds the prefix. Pack the owner on the connection running the script
     * because phpredis leaves Lua arguments untouched. Give the lock the raw
     * owner so RedisLock::release() packs it exactly once.
     */
    protected function claimSlot(string $id): false|Lock
    {
        // Redis rejects MGET without keys.
        if ($this->prefixedSlots === []) {
            return false;
        }

        /** @var RedisStore $store */
        $store = $this->store;
        $lockConnection = $store->lockConnection();

        StoreContext::ensureNotQueuing($lockConnection);

        return $lockConnection->withConnection(function (RedisConnection $connection) use ($id, $store): false|Lock {
            $packedOwner = $connection->pack([$id])[0];

            $result = $connection->evalWithShaCache(
                LuaScripts::acquireConcurrencySlot(),
                $this->prefixedSlots,
                [$this->name, $this->releaseAfter, $packedOwner],
            );

            return is_string($result) ? $store->lock($result, $this->releaseAfter, $id) : false;
        });
    }
}
