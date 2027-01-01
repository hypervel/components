<?php

declare(strict_types=1);

namespace Hypervel\Cache;

use Hypervel\Cache\Exceptions\UnsupportedModelCacheStoreException;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Redis\RedisConfig;
use Hypervel\Redis\RedisSerializer;

use function filter_var;
use function ini_get;
use function sprintf;

class ModelCacheStoreValidator
{
    /**
     * Create a model cache store validator.
     */
    public function __construct(
        private readonly RedisConfig $redisConfig,
    ) {
    }

    /**
     * Validate that the store can safely cache models.
     *
     * @throws UnsupportedModelCacheStoreException
     */
    public function validate(CacheRepository $repository, string $feature): void
    {
        $this->validateStore($repository->getStore(), $feature);
    }

    public function validateTags(CacheRepository $repository, string $feature): void
    {
        if (! $repository->supportsTags()) {
            throw new UnsupportedModelCacheStoreException(
                "{$feature} requires a Redis cache store with tags enabled.",
            );
        }
    }

    /**
     * Validate a model cache store.
     *
     * @throws UnsupportedModelCacheStoreException
     */
    private function validateStore(Store $store, string $feature): void
    {
        if ($store instanceof StackStore) {
            throw new UnsupportedModelCacheStoreException(sprintf(
                '%s cannot use cache stack [%s] because an upper layer can retain an identity cache entry in another worker or node after invalidation.',
                $feature,
                $store::class,
            ));
        }

        if ($store instanceof RedisStore) {
            $this->validateRedisStore($store, $feature);
        } elseif (! ($store instanceof DatabaseStore
            || $store instanceof FileStore
            || $store instanceof SwooleStore)) {
            throw new UnsupportedModelCacheStoreException(sprintf(
                '%s does not support cache store [%s].',
                $feature,
                $store::class,
            ));
        }
    }

    /**
     * Validate that a Redis serializer preserves model objects.
     *
     * @throws UnsupportedModelCacheStoreException
     */
    private function validateRedisStore(RedisStore $store, string $feature): void
    {
        $connection = $store->getContext()->connectionName();
        $serializer = $this->redisConfig->connectionConfig($connection)['options']['serializer'] ?? RedisSerializer::None;
        $reason = match ($serializer) {
            RedisSerializer::None, RedisSerializer::Php, RedisSerializer::Igbinary => null,
            RedisSerializer::Json => 'the JSON serializer converts model objects to arrays',
            RedisSerializer::MsgPack => filter_var(ini_get('msgpack.php_only'), FILTER_VALIDATE_BOOL)
                ? null
                : 'msgpack.php_only=1 is required to preserve model objects',
        };

        if ($reason !== null) {
            throw new UnsupportedModelCacheStoreException(
                "{$feature} does not support Redis cache connection [{$connection}] with serializer [{$serializer->value}] because {$reason}.",
            );
        }
    }
}
