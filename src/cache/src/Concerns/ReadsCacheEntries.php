<?php

declare(strict_types=1);

namespace Hypervel\Cache\Concerns;

use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\CacheMissed;
use Hypervel\Cache\Events\KeyRetrievalFailed;
use Hypervel\Cache\Events\ManyKeysRetrievalFailed;
use Hypervel\Cache\Events\RetrievingKey;
use Hypervel\Cache\Events\RetrievingManyKeys;
use Hypervel\Cache\StoredValue;
use Hypervel\Contracts\Cache\RawReadable;
use Hypervel\Coroutine\Coroutine;
use Throwable;
use UnitEnum;

use function array_values;
use function Hypervel\Support\enum_value;
use function is_null;

/** @internal */
trait ReadsCacheEntries
{
    /**
     * Retrieve multiple items from the cache by key.
     *
     * @param iterable<string|UnitEnum> $keys
     * @return array<array-key, mixed>
     */
    public function getMany(iterable $keys, mixed $default = null): array
    {
        $resolvedKeys = [];

        foreach ($keys as $key) {
            $name = (string) ($key instanceof UnitEnum ? enum_value($key) : $key);
            $resolvedKeys[$name] = $name;
        }

        $resolvedKeys = array_values($resolvedKeys);
        $results = [];

        foreach ($this->manyRaw($resolvedKeys) as $key => $value) {
            $results[$key] = StoredValue::unwrap($value) ?? value($default);
        }

        return $results;
    }

    /**
     * Preserve cached nulls and refresh metadata. Events expose only the public value.
     *
     * @internal
     */
    public function getRaw(UnitEnum|string $key): mixed
    {
        $key = $key instanceof UnitEnum ? (string) enum_value($key) : $key;

        if ($this->events?->hasListeners(RetrievingKey::class)) {
            $this->event(new RetrievingKey($this->getName(), $key));
        }

        try {
            // Raw-readable wrappers already passed the value through an inner Repository.
            if ($this->store instanceof RawReadable) {
                $value = $this->store->getRaw($key);
            } else {
                $value = $this->handleIncompleteClass(
                    $key,
                    $this->store->get($key)
                );
            }
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(KeyRetrievalFailed::class)) {
                $this->event(new KeyRetrievalFailed($this->getName(), $key, $exception));
            }

            throw $exception;
        }

        if (is_null($value)) {
            if ($this->events?->hasListeners(CacheMissed::class)) {
                $this->event(new CacheMissed($this->getName(), $key));
            }
        } elseif ($this->events?->hasListeners(CacheHit::class)) {
            $this->event(new CacheHit($this->getName(), $key, StoredValue::unwrap($value)));
        }

        return $value;
    }

    /**
     * Batch equivalent of getRaw(). Report retrieval failures before dispatching any hit events.
     *
     * @internal
     * @param list<string> $keys
     * @return array<array-key, mixed> keyed by the requested keys
     */
    public function manyRaw(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        if ($this->events?->hasListeners(RetrievingManyKeys::class)) {
            $this->event(new RetrievingManyKeys($this->getName(), $keys));
        }

        $rawReadable = $this->store instanceof RawReadable;

        try {
            $storeValues = $rawReadable
                ? $this->store->manyRaw($keys)
                : $this->store->many($keys);

            $result = [];
            foreach ($keys as $key) {
                $value = $storeValues[$key] ?? null;

                // Raw-readable wrappers already passed the value through an inner Repository.
                if (! $rawReadable) {
                    $value = $this->handleIncompleteClass($key, $value);
                }

                $result[$key] = $value;
            }
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception) && $this->events?->hasListeners(ManyKeysRetrievalFailed::class)) {
                $this->event(new ManyKeysRetrievalFailed($this->getName(), $keys, $exception));
            }

            throw $exception;
        }

        // Defer terminals until every value is normalized so handler failure cannot follow partial success.
        // The outer fast path cannot miss a new listener because nothing yields before this method returns.
        if (
            $this->events?->hasListeners(CacheMissed::class)
            || $this->events?->hasListeners(CacheHit::class)
        ) {
            // PHP stores numeric-string keys as integers; event keys must be strings.
            foreach ($result as $key => $value) {
                // Keep the per-class checks live: an earlier hit listener may register
                // a miss listener, or vice versa, before a later result is dispatched.
                if (is_null($value)) {
                    if ($this->events?->hasListeners(CacheMissed::class)) {
                        $this->event(new CacheMissed($this->getName(), (string) $key));
                    }
                } elseif ($this->events?->hasListeners(CacheHit::class)) {
                    $this->event(new CacheHit($this->getName(), (string) $key, StoredValue::unwrap($value)));
                }
            }
        }

        return $result;
    }
}
