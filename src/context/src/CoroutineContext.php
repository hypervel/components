<?php

declare(strict_types=1);

namespace Hypervel\Context;

use ArrayObject;
use Closure;
use Hypervel\Engine\Exceptions\CoroutineDestroyedException;
use Hypervel\Support\Attributes\TestsOnly;
use Swoole\Coroutine;
use UnitEnum;

use function array_flip;
use function array_intersect_key;
use function Hypervel\Support\enum_value;
use function is_null;
use function is_string;
use function sprintf;

/**
 * @template TKey of string
 * @template TValue
 */
class CoroutineContext
{
    /** @var array<TKey, TValue> */
    protected static array $nonCoroutineContext = [];

    /**
     * Store a value in the current context.
     *
     * @param TKey $id
     * @param TValue $value
     * @return TValue
     *
     * @throws CoroutineDestroyedException
     */
    public static function set(UnitEnum|string $id, mixed $value, ?int $coroutineId = null): mixed
    {
        if (! is_string($id)) {
            $id = enum_value($id);
        }

        $context = Coroutine::getContext($coroutineId ?? 0);

        if ($context !== null) {
            $context[$id] = $value;
        } elseif ($coroutineId === null) {
            static::$nonCoroutineContext[$id] = $value;
        } else {
            throw new CoroutineDestroyedException(sprintf('Coroutine #%d has been destroyed.', $coroutineId));
        }

        return $value;
    }

    /**
     * Retrieve a value from the current context.
     *
     * @param TKey $id
     * @return TValue
     */
    public static function get(UnitEnum|string $id, mixed $default = null, ?int $coroutineId = null): mixed
    {
        if (! is_string($id)) {
            $id = enum_value($id);
        }

        $context = Coroutine::getContext($coroutineId ?? 0);

        if ($context !== null) {
            return $context[$id] ?? $default;
        }

        return $coroutineId === null
            ? static::$nonCoroutineContext[$id] ?? $default
            : $default;
    }

    /**
     * Determine if a value exists in the current context.
     *
     * @param TKey $id
     */
    public static function has(UnitEnum|string $id, ?int $coroutineId = null): bool
    {
        if (! is_string($id)) {
            $id = enum_value($id);
        }

        $context = Coroutine::getContext($coroutineId ?? 0);

        if ($context !== null) {
            return isset($context[$id]);
        }

        return $coroutineId === null && isset(static::$nonCoroutineContext[$id]);
    }

    /**
     * Remove a value from the current context.
     *
     * @param TKey $id
     */
    public static function forget(UnitEnum|string $id, ?int $coroutineId = null): void
    {
        if (! is_string($id)) {
            $id = enum_value($id);
        }

        $context = Coroutine::getContext($coroutineId ?? 0);

        if ($context !== null) {
            unset($context[$id]);
        } elseif ($coroutineId === null) {
            unset(static::$nonCoroutineContext[$id]);
        }
    }

    /**
     * Copy context from another coroutine into the current coroutine.
     *
     * Merges into the current coroutine's context — existing values that are
     * not in the source are preserved. Matching keys are overwritten.
     *
     * @param array<array-key> $keys
     */
    public static function copyFrom(int $fromCoroutineId, array $keys = []): void
    {
        static::setMany(
            static::captureFrom($keys, $fromCoroutineId),
            Coroutine::getCid(),
        );
    }

    /**
     * Capture context values as an array.
     *
     * Replicable values are copied and non-copyable values are omitted in the
     * calling coroutine at capture time.
     *
     * @param array<array-key> $keys
     * @return array<TKey, TValue>
     */
    public static function captureFrom(array $keys = [], ?int $fromCoroutineId = null): array
    {
        $from = Coroutine::getContext($fromCoroutineId ?? 0);

        if ($from === null) {
            return [];
        }

        $map = $keys
            ? array_intersect_key($from->getArrayCopy(), array_flip($keys))
            : $from->getArrayCopy();

        return self::prepareForCopy($map);
    }

    /**
     * Retrieve a value and replace it with the result of a closure.
     *
     * @param TKey $id
     * @param (Closure(TValue):TValue) $closure
     */
    public static function override(UnitEnum|string $id, Closure $closure, ?int $coroutineId = null): mixed
    {
        $value = $closure(self::get($id, null, $coroutineId));

        return self::set($id, $value, $coroutineId);
    }

    /**
     * Retrieve the value and store it if not exists.
     *
     * @param TKey $id
     * @param TValue $value
     * @return TValue
     */
    public static function getOrSet(UnitEnum|string $id, mixed $value, ?int $coroutineId = null): mixed
    {
        return self::get($id, null, $coroutineId) ?? self::set($id, value($value), $coroutineId);
    }

    /**
     * Set multiple key-value pairs in the context.
     *
     * @param array<array-key, mixed> $values
     */
    public static function setMany(array $values, ?int $coroutineId = null): void
    {
        if ($values === []) {
            return;
        }

        $context = Coroutine::getContext($coroutineId ?? 0);

        if ($context !== null) {
            foreach ($values as $key => $value) {
                $context[(string) $key] = $value;
            }

            return;
        }

        if ($coroutineId !== null) {
            throw new CoroutineDestroyedException(sprintf('Coroutine #%d has been destroyed.', $coroutineId));
        }

        foreach ($values as $key => $value) {
            static::$nonCoroutineContext[(string) $key] = $value;
        }
    }

    /**
     * Copy context data from non-coroutine context to the specified coroutine context.
     *
     * Merges into the target coroutine's context — existing values that are
     * not in the source are preserved. Matching keys are overwritten.
     *
     * @param array<array-key> $keys
     */
    public static function copyFromNonCoroutine(array $keys = [], ?int $coroutineId = null): void
    {
        if (is_null($context = Coroutine::getContext($coroutineId ?? 0))) {
            return;
        }

        if ($keys) {
            $map = array_intersect_key(static::$nonCoroutineContext, array_flip($keys));
        } else {
            $map = static::$nonCoroutineContext;
        }

        $map = self::prepareForCopy($map);

        foreach ($map as $key => $value) {
            $context[$key] = $value;
        }
    }

    /**
     * Copy context data from the specified coroutine context to non-coroutine context.
     *
     * This copies coroutine-local values into worker-global storage, so
     * request-time use can leak or race across concurrent requests.
     *
     * @param array<array-key> $keys
     */
    #[TestsOnly]
    public static function copyToNonCoroutine(array $keys = [], ?int $coroutineId = null): void
    {
        if (is_null($context = Coroutine::getContext($coroutineId ?? 0))) {
            return;
        }

        $map = $keys
            ? array_intersect_key($context->getArrayCopy(), array_flip($keys))
            : $context->getArrayCopy();

        $map = self::prepareForCopy($map);

        foreach ($map as $key => $value) {
            static::$nonCoroutineContext[(string) $key] = $value;
        }
    }

    /**
     * Prepare context values for copying.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function prepareForCopy(array $values): array
    {
        foreach ($values as $key => $value) {
            if ($value instanceof NonCopyableContext) {
                unset($values[$key]);

                continue;
            }

            if ($value instanceof ReplicableContext) {
                $values[$key] = $value->replicate();
            }
        }

        return $values;
    }

    /**
     * Store a value in non-coroutine context only.
     *
     * This writes worker-global storage even from a coroutine, so
     * request-time use can leak state between concurrent requests.
     *
     * @param TKey $id
     * @param TValue $value
     * @return TValue
     */
    #[TestsOnly]
    public static function setNonCoroutine(UnitEnum|string $id, mixed $value): mixed
    {
        return static::$nonCoroutineContext[is_string($id) ? $id : enum_value($id)] = $value;
    }

    /**
     * Get a value from non-coroutine context only.
     *
     * Unlike get() which reads from coroutine context when inside a coroutine,
     * this always reads from non-coroutine storage regardless of current context.
     *
     * @param TKey $id
     * @param TValue $default
     * @return TValue
     */
    public static function getFromNonCoroutine(UnitEnum|string $id, mixed $default = null): mixed
    {
        return static::$nonCoroutineContext[is_string($id) ? $id : enum_value($id)] ?? $default;
    }

    /**
     * Clear specific keys from non-coroutine context only.
     *
     * This mutates worker-global storage, so request-time use can race with
     * concurrent requests using the same keys.
     *
     * @param array<array-key> $keys
     */
    #[TestsOnly]
    public static function clearFromNonCoroutine(array $keys): void
    {
        foreach ($keys as $key) {
            unset(static::$nonCoroutineContext[$key]);
        }
    }

    /**
     * Flush all context data for the specified coroutine.
     */
    public static function flush(?int $coroutineId = null): void
    {
        $context = Coroutine::getContext($coroutineId ?? 0);

        if ($context !== null) {
            $context->exchangeArray([]);
        } elseif ($coroutineId === null) {
            static::$nonCoroutineContext = [];
        }
    }

    /**
     * Get the raw context storage for the current or specified coroutine.
     *
     * @return null|array<TKey, TValue>|ArrayObject<TKey, TValue>
     */
    public static function getContainer(?int $coroutineId = null): array|ArrayObject|null
    {
        $context = Coroutine::getContext($coroutineId ?? 0);

        if ($context !== null) {
            return $context;
        }

        return $coroutineId === null ? static::$nonCoroutineContext : null;
    }
}
