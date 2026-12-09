<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Log\Context\Repository;

/**
 * @method static \Hypervel\Log\Context\Repository add(array<array-key, mixed>|string $key, mixed $value = null)
 * @method static \Hypervel\Log\Context\Repository addHidden(array<array-key, mixed>|string $key, mixed $value = null)
 * @method static \Hypervel\Log\Context\Repository addHiddenIf(string $key, mixed $value)
 * @method static \Hypervel\Log\Context\Repository addIf(string $key, mixed $value)
 * @method static array<array-key, mixed> all()
 * @method static array<array-key, mixed> allHidden()
 * @method static \Hypervel\Log\Context\Repository decrement(string $key, int $amount = 1)
 * @method static \Hypervel\Log\Context\Repository dehydrating((callable(\Hypervel\Log\Context\Repository): mixed) $callback)
 * @method static array<array-key, mixed> except(array<int, int|string> $keys)
 * @method static array<array-key, mixed> exceptHidden(array<int, int|string> $keys)
 * @method static \Hypervel\Log\Context\Repository flush()
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static \Hypervel\Log\Context\Repository forget(array<int, int|string>|string $key)
 * @method static \Hypervel\Log\Context\Repository forgetHidden(array<int, int|string>|string $key)
 * @method static mixed get(string $key, mixed $default = null)
 * @method static mixed getHidden(string $key, mixed $default = null)
 * @method static \Hypervel\Log\Context\Repository getInstance()
 * @method static \Hypervel\Log\Context\Repository handleUnserializeExceptionsUsing(callable|null $callback)
 * @method static bool has(string $key)
 * @method static bool hasHidden(string $key)
 * @method static bool hasInstance()
 * @method static bool hasMacro(string $name)
 * @method static bool hiddenStackContains(string $key, mixed $value, bool $strict = false)
 * @method static \Hypervel\Log\Context\Repository hydrated((callable(\Hypervel\Log\Context\Repository): mixed) $callback)
 * @method static \Hypervel\Log\Context\Repository increment(string $key, int $amount = 1)
 * @method static bool isEmpty()
 * @method static void macro(string $name, callable|object $macro)
 * @method static bool missing(string $key)
 * @method static bool missingHidden(string $key)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static array<array-key, mixed> only(array<int, int|string> $keys)
 * @method static array<array-key, mixed> onlyHidden(array<int, int|string> $keys)
 * @method static mixed pop(string $key)
 * @method static mixed popHidden(string $key)
 * @method static mixed pull(string $key, mixed $default = null)
 * @method static mixed pullHidden(string $key, mixed $default = null)
 * @method static \Hypervel\Log\Context\Repository push(string $key, mixed ...$values)
 * @method static \Hypervel\Log\Context\Repository pushHidden(string $key, mixed ...$values)
 * @method static mixed remember(string $key, mixed $value)
 * @method static mixed rememberHidden(string $key, mixed $value)
 * @method static \Hypervel\Log\Context\Repository replicate()
 * @method static \Hypervel\Database\Eloquent\Model restoreModel(\Hypervel\Contracts\Database\ModelIdentifier $value)
 * @method static TReturn scope<TReturn of mixed>((callable(): TReturn) $callback, array<array-key, mixed> $data = [], array<array-key, mixed> $hidden = [])
 * @method static bool stackContains(string $key, mixed $value, bool $strict = false)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Log\Context\Repository|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Log\Context\Repository, bool>|TUnlessReturnType : \Hypervel\Log\Context\Repository|TUnlessReturnType) : \Hypervel\Log\Context\Repository|TUnlessReturnType) unless<TUnlessParameter, TUnlessReturnType = never>(null|\Closure(\Hypervel\Log\Context\Repository): TUnlessParameter|TUnlessParameter $value = null, null|callable(\Hypervel\Log\Context\Repository, TUnlessParameter): (null|TUnlessReturnType|void) $callback = null, null|callable(\Hypervel\Log\Context\Repository, TUnlessParameter): (null|TUnlessReturnType|void) $default = null)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Log\Context\Repository|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Log\Context\Repository, bool>|TWhenReturnType : \Hypervel\Log\Context\Repository|TWhenReturnType) : \Hypervel\Log\Context\Repository|TWhenReturnType) when<TWhenParameter, TWhenReturnType = never>(null|\Closure(\Hypervel\Log\Context\Repository): TWhenParameter|TWhenParameter $value = null, null|callable(\Hypervel\Log\Context\Repository, TWhenParameter): (null|TWhenReturnType|void) $callback = null, null|callable(\Hypervel\Log\Context\Repository, TWhenParameter): (null|TWhenReturnType|void) $default = null)
 *
 * @see \Hypervel\Log\Context\Repository
 */
class Context extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return Repository::class;
    }

    /**
     * Resolve the facade root instance from the coroutine context.
     *
     * Resolve directly from CoroutineContext, which also owns the instance
     * returned by the container binding.
     */
    protected static function resolveFacadeInstance(string $name): mixed
    {
        if (isset(static::$resolvedInstance[$name])) {
            return static::$resolvedInstance[$name];
        }

        return Repository::getInstance();
    }
}
