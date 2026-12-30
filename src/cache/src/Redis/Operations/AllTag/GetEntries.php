<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Operations\AllTag;

use Generator;
use Hypervel\Cache\Redis\Support\StoreContext;
use Hypervel\Redis\RedisConnection;
use Hypervel\Support\LazyCollection;

use function array_keys;

class GetEntries
{
    /**
     * Create a new get-entries operation instance.
     */
    public function __construct(
        private readonly StoreContext $context,
    ) {
    }

    /**
     * Get all cache key entries across the given tag sorted sets.
     *
     * @param array<string> $tagIds Array of tag identifiers (e.g., "_all:tag:users:entries")
     * @return LazyCollection<int, string> Cache keys without the prefix; keys may repeat across scan pages
     */
    public function execute(array $tagIds): LazyCollection
    {
        $context = $this->context;
        $prefix = $this->context->prefix();

        return new LazyCollection(function () use ($context, $prefix, $tagIds): Generator {
            foreach ($tagIds as $tagId) {
                $cursor = null;

                do {
                    $entries = $context->withConnection(
                        function (RedisConnection $connection) use ($context, $prefix, $tagId, &$cursor): array {
                            return $context->scanPage($connection, static function () use ($connection, $prefix, $tagId, &$cursor): mixed {
                                return $connection->zscan($prefix . $tagId, $cursor, null, 1000);
                            });
                        }
                    );

                    foreach (array_keys($entries) as $entry) {
                        yield (string) $entry;
                    }
                } while ($cursor !== 0);
            }
        });
    }
}
