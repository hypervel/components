<?php

declare(strict_types=1);

namespace Hypervel\Cache\Redis\Support;

use Hypervel\Cache\SerializableClassPolicy;
use Hypervel\Redis\RedisConnection;

use function array_key_exists;
use function count;
use function is_array;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function serialize;
use function unserialize;

/**
 * Handles serialization for cache values.
 *
 * This class centralizes the serialization logic needed for both
 * regular Redis operations and Lua script ARGV parameters.
 *
 * Writes use the live connection for packing. Reads carry its serializer mode
 * out of the checkout because a PHP wakeup hook may need the same pool slot.
 */
class Serialization
{
    private const string NATIVE_VALUE_KEY = '__hypervel_cache_native_value';

    /**
     * Create a new serialization instance.
     *
     * @param null|array<array-key, class-string>|bool $serializableClasses
     */
    public function __construct(
        protected array|bool|null $serializableClasses = null,
        protected ?SerializableClassPolicy $serializableClassPolicy = null,
    ) {
    }

    /**
     * Serialize a value for storage in Redis.
     *
     * Prepare the value for the connection's serializer or use PHP serialization.
     *
     * @param RedisConnection $connection The connection to use for serialization checks
     * @param mixed $value The value to serialize
     * @return mixed The serialized value
     */
    public function serialize(RedisConnection $connection, mixed $value): mixed
    {
        if ($connection->serialized()) {
            return $this->prepareNativeValue($value);
        }

        return $this->phpSerialize($value);
    }

    /**
     * Serialize a value for use in Lua script ARGV.
     *
     * PhpRedis does not automatically serialize or compress Lua arguments.
     *
     * @param RedisConnection $connection The connection to use for serialization
     * @param mixed $value The value to serialize
     * @return string The serialized value suitable for Lua ARGV
     */
    public function serializeForLua(RedisConnection $connection, mixed $value): string
    {
        if ($connection->serialized()) {
            return $connection->pack([$this->prepareNativeValue($value)])[0];
        }

        $serialized = $this->phpSerialize($value);

        if ($connection->compressed()) {
            // Lua arguments need native packing for compression. Preserve numeric types for pack_ignore_numbers.
            return $connection->pack([$serialized])[0];
        }

        return (string) $serialized;
    }

    /**
     * Pack a batch of Lua arguments in key order using the current connection's options.
     *
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    public function serializeManyForLua(RedisConnection $connection, array $values): array
    {
        $native = $connection->serialized();
        $pack = $native || $connection->compressed();
        $arguments = [];

        foreach ($values as $value) {
            $prepared = $native ? $this->prepareNativeValue($value) : $this->phpSerialize($value);
            $arguments[] = $pack ? $prepared : (string) $prepared;
        }

        return $pack ? $connection->pack($arguments) : $arguments;
    }

    /**
     * Unserialize a value retrieved from Redis.
     */
    public function unserialize(mixed $value, bool $nativeSerializer): mixed
    {
        if ($value === null || $value === false) {
            return null;
        }

        if (! $nativeSerializer) {
            return $this->phpUnserialize($value);
        }

        if (! $this->isWrappedNativeValue($value)) {
            return $value;
        }

        // JSON can decode a whole float as an integer. Integers are never wrapped.
        $wrapped = $value[self::NATIVE_VALUE_KEY];
        return is_int($wrapped) ? (float) $wrapped : $wrapped;
    }

    /**
     * Keep false distinct from misses and prevent pack_ignore_numbers from rounding floats.
     */
    private function prepareNativeValue(mixed $value): mixed
    {
        // Wrap literal copies of the envelope too, so decoding one layer preserves them.
        return $value === false || is_float($value) || $this->isWrappedNativeValue($value)
            ? [self::NATIVE_VALUE_KEY => $value]
            : $value;
    }

    /**
     * @phpstan-assert-if-true array{__hypervel_cache_native_value: mixed} $value
     */
    private function isWrappedNativeValue(mixed $value): bool
    {
        return is_array($value) && count($value) === 1 && array_key_exists(self::NATIVE_VALUE_KEY, $value);
    }

    private function phpSerialize(mixed $value): int|string
    {
        return is_int($value) || (is_string($value) && is_numeric($value))
            ? $value
            : serialize($value);
    }

    /**
     * PHP unserialize a value.
     */
    private function phpUnserialize(mixed $value): mixed
    {
        if (is_numeric($value)) {
            return $value;
        }

        if ($this->serializableClassPolicy !== null) {
            return $this->serializableClassPolicy->unserialize((string) $value);
        }

        if ($this->serializableClasses !== null) {
            return unserialize((string) $value, ['allowed_classes' => $this->serializableClasses]);
        }

        return unserialize((string) $value);
    }
}
