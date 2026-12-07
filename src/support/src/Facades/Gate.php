<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Contracts\Auth\Access\Gate as GateContract;

/**
 * @method static array<string, callable> abilities()
 * @method static \Hypervel\Auth\Access\Gate after(callable $callback)
 * @method static \Hypervel\Auth\Access\Response allowIf(mixed $condition, string|null $message = null, string|int|null $code = null)
 * @method static bool allows(iterable<array-key, string|\UnitEnum>|string|\UnitEnum $ability, mixed $arguments = [])
 * @method static bool any(iterable<array-key, string|\UnitEnum>|string|\UnitEnum $abilities, mixed $arguments = [])
 * @method static \Hypervel\Auth\Access\Response authorize(\UnitEnum|string $ability, mixed $arguments = [])
 * @method static \Hypervel\Auth\Access\Gate before(callable $callback)
 * @method static bool check(iterable<array-key, string|\UnitEnum>|string|\UnitEnum $abilities, mixed $arguments = [])
 * @method static \Hypervel\Auth\Access\Gate defaultDenialResponse(\Hypervel\Auth\Access\Response $response)
 * @method static \Hypervel\Auth\Access\Gate define(\UnitEnum|string $ability, array{class-string, string}|callable|string $callback)
 * @method static bool denies(iterable<array-key, string|\UnitEnum>|string|\UnitEnum $ability, mixed $arguments = [])
 * @method static \Hypervel\Auth\Access\Response denyAsNotFound(string|null $message = null, string|int|null $code = null)
 * @method static \Hypervel\Auth\Access\Response denyIf(mixed $condition, string|null $message = null, string|int|null $code = null)
 * @method static \Hypervel\Auth\Access\Response denyWithStatus(int $status, string|null $message = null, string|int|null $code = null)
 * @method static void flushState()
 * @method static \Hypervel\Auth\Access\Gate forUser(mixed $user)
 * @method static mixed getPolicyFor(object|string $class)
 * @method static \Hypervel\Auth\Access\Gate guessPolicyNamesUsing(callable $callback)
 * @method static bool has(array<array-key, string|\UnitEnum>|string|\UnitEnum $ability)
 * @method static \Hypervel\Auth\Access\Response inspect(\UnitEnum|string $ability, mixed $arguments = [])
 * @method static bool none(iterable<array-key, string|\UnitEnum>|string|\UnitEnum $abilities, mixed $arguments = [])
 * @method static array<string, string> policies()
 * @method static \Hypervel\Auth\Access\Gate policy(string $class, string $policy)
 * @method static mixed raw(string $ability, mixed $arguments = [])
 * @method static mixed resolvePolicy(object|string $class)
 * @method static \Hypervel\Auth\Access\Gate resource(string $name, string $class, null|array<string, string> $abilities = null)
 * @method static \Hypervel\Database\Eloquent\Builder<TModel> scope<TModel of \Hypervel\Database\Eloquent\Model>(\UnitEnum|string $ability, \Hypervel\Database\Eloquent\Builder<TModel> $query)
 * @method static \Hypervel\Contracts\Database\Query\Expression|\Hypervel\Database\Query\Builder select(\UnitEnum|string $ability, \Hypervel\Database\Eloquent\Builder<covariant \Hypervel\Database\Eloquent\Model>|string|\Hypervel\Database\Eloquent\Model $query)
 * @method static \Hypervel\Auth\Access\Gate setContainer(\Hypervel\Contracts\Container\Container $container)
 *
 * @see \Hypervel\Auth\Access\Gate
 */
class Gate extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return GateContract::class;
    }
}
