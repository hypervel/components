<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Cache;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Attributes\BootOnly;

use function array_diff_key;
use function array_flip;
use function array_key_exists;

class TenantAccessCache
{
    /**
     * The coroutine-local access-decision memo key.
     */
    public const string MEMO_CONTEXT_KEY = '__tenancy.access_cache';

    /**
     * Table invalidators keyed by logical table name.
     *
     * @var array<string, array{cacheKey: Closure(string, array<string, mixed>): ?string, rawPurgeColumn: ?string}>
     */
    protected array $tableInvalidators = [];

    /**
     * Create the tenant access cache.
     */
    public function __construct(protected TenancyCache $cache)
    {
    }

    /**
     * Register cache-key extraction for bulk imports and raw purges of an access table.
     *
     * On the shared cache, registrations affect every later import and raw purge.
     *
     * @param Closure(string, array<string, mixed>): ?string $cacheKey
     */
    #[BootOnly(whenShared: true)]
    public function registerTable(
        string $table,
        Closure $cacheKey,
        ?string $rawPurgeColumn = null,
    ): void {
        $this->tableInvalidators[$table] = [
            'cacheKey' => $cacheKey,
            'rawPurgeColumn' => $rawPurgeColumn,
        ];
    }

    /**
     * Return the registered invalidator for a table, if any.
     *
     * @return null|array{cacheKey: Closure(string, array<string, mixed>): ?string, rawPurgeColumn: ?string}
     */
    public function tableInvalidator(string $table): ?array
    {
        return $this->tableInvalidators[$table] ?? null;
    }

    /**
     * Retrieve or fill a memoized access decision.
     *
     * @template TValue
     *
     * @param Closure(): Model $source
     * @param Closure(): TValue $read
     * @return TValue
     */
    public function remember(
        string $key,
        Closure $source,
        Closure $read,
    ): mixed {
        if ($this->cache->hasApplicableTransaction($source)) {
            return $read();
        }

        $memo = $this->memo();

        if (array_key_exists($key, $memo)) {
            return $memo[$key];
        }

        $value = $this->cache->remember($key, $source, $read);
        $memo = $this->memo();
        $memo[$key] = $value;
        CoroutineContext::set(self::MEMO_CONTEXT_KEY, $memo);

        return $value;
    }

    /**
     * Evict access decisions from this coroutine and the shared store.
     *
     * @param list<string> $keys
     */
    public function forget(array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $memo = $this->memo();

        if ($memo !== []) {
            $remaining = array_diff_key($memo, array_flip($keys));

            if ($remaining === []) {
                CoroutineContext::forget(self::MEMO_CONTEXT_KEY);
            } else {
                CoroutineContext::set(self::MEMO_CONTEXT_KEY, $remaining);
            }
        }

        $this->cache->forget($keys);
    }

    /**
     * Evict access decisions after the active transaction commits.
     *
     * @param list<string> $keys
     */
    public function forgetAfterCommit(
        ConnectionInterface $connection,
        array $keys,
    ): void {
        if ($keys === []) {
            return;
        }

        $connection->afterCommitOrNow(fn () => $this->forget($keys));
    }

    /**
     * Return the coroutine-local decision memo.
     *
     * @return array<string, mixed>
     */
    protected function memo(): array
    {
        return CoroutineContext::get(self::MEMO_CONTEXT_KEY, []);
    }
}
