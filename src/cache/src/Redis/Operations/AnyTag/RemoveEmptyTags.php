<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AnyTag;

use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;
use RedisException;

use function array_map;
use function is_int;

class RemoveEmptyTags
{
    /**
     * Create a new empty-tag cleanup operation.
     */
    public function __construct(
        private readonly StoreContext $context,
    ) {
    }

    /**
     * Deregister empty hashes while preserving concurrent registrations.
     *
     * @param array<int, string> $tags
     * @return array{empty: int, removed: int}
     */
    public function execute(RedisConnection $connection, array $tags): array
    {
        $tagKeys = array_map($this->context->tagHashKey(...), $tags);
        $registryKey = $this->context->registryKey();

        if (! $this->context->spansSlots($connection)) {
            /** @var array{int, int} $result */
            $result = $connection->evalWithShaCache(
                $this->removeEmptyTagsScript(),
                [$registryKey, ...$tagKeys],
                $this->context->anyTagMembers($connection, $tags),
            );

            return ['empty' => $result[0], 'removed' => $result[1]];
        }

        $empty = 0;
        $removed = 0;

        foreach ($tags as $index => $tag) {
            $tagKey = $tagKeys[$index];

            if ($this->context->countReply($connection, $connection->hlen($tagKey)) !== 0) {
                continue;
            }

            $registryRemoved = $this->context->countReply($connection, $connection->zrem($registryKey, $tag));

            // Keep revived hashes discoverable even when Redis refuses the
            // second check. NX preserves a score already published by a writer.
            $length = $connection->hlen($tagKey);
            if ($length !== 0) {
                $error = is_int($length) ? null : ($connection->getLastError() ?? 'Redis HLEN failed.');
                $restored = $connection->zadd($registryKey, ['NX'], StoreContext::MAX_EXPIRY, $tag);
                $this->context->countReply($connection, $restored);

                if ($error !== null) {
                    throw new RedisException($error);
                }

                continue;
            }

            ++$empty;
            $removed += $registryRemoved;
        }

        return ['empty' => $empty, 'removed' => $removed];
    }

    /**
     * Deregister empty hashes atomically and return the cleanup counts.
     */
    protected function removeEmptyTagsScript(): string
    {
        return <<<'LUA'
            local empty = 0
            local removed = 0

            for i = 2, #KEYS do
                if redis.call('HLEN', KEYS[i]) == 0 then
                    empty = empty + 1
                    removed = removed + redis.call('ZREM', KEYS[1], ARGV[i - 1])
                end
            end

            return {empty, removed}
            LUA;
    }
}
