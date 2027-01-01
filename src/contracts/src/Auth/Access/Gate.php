<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Auth\Access;

use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Auth\Access\Response;
use Hypervel\Contracts\Database\Query\Expression as ExpressionContract;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Support\Attributes\BootOnly;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use UnitEnum;

interface Gate
{
    /**
     * Determine if a given ability has been defined.
     *
     * @param array<array-key, string|UnitEnum>|string|UnitEnum $ability
     */
    public function has(array|UnitEnum|string $ability): bool;

    /**
     * Define a new ability.
     *
     * @param array{class-string, string}|callable|string $callback
     * @return $this
     *
     * @throws InvalidArgumentException
     */
    #[BootOnly(whenShared: true)]
    public function define(UnitEnum|string $ability, array|callable|string $callback): static;

    /**
     * Define abilities for a resource.
     *
     * @param null|array<string, string> $abilities
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function resource(string $name, string $class, ?array $abilities = null): static;

    /**
     * Define a policy class for a given class type.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function policy(string $class, string $policy): static;

    /**
     * Specify a callback to be used to guess policy names.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function guessPolicyNamesUsing(callable $callback): static;

    /**
     * Set the default denial response for gates and policies.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function defaultDenialResponse(Response $response): static;

    /**
     * Register a callback to run before authorization. It returns a Response to decide the check or null to continue.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function before(callable $callback): static;

    /**
     * Register a callback to run after authorization. It returns a Response only for an unanswered check, otherwise null.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function after(callable $callback): static;

    /**
     * Perform an on-demand authorization check. Throw an authorization exception if the condition or callback is false.
     *
     * @throws AuthorizationException
     */
    public function allowIf(mixed $condition, ?string $message = null, int|string|null $code = null): Response;

    /**
     * Perform an on-demand authorization check. Throw an authorization exception if the condition or callback is true.
     *
     * @throws AuthorizationException
     */
    public function denyIf(mixed $condition, ?string $message = null, int|string|null $code = null): Response;

    /**
     * Determine if all of the given abilities should be granted for the current user.
     *
     * @param iterable<array-key, string|UnitEnum>|string|UnitEnum $ability
     */
    public function allows(iterable|UnitEnum|string $ability, mixed $arguments = []): bool;

    /**
     * Determine if any of the given abilities should be denied for the current user.
     *
     * @param iterable<array-key, string|UnitEnum>|string|UnitEnum $ability
     */
    public function denies(iterable|UnitEnum|string $ability, mixed $arguments = []): bool;

    /**
     * Determine if all of the given abilities should be granted for the current user.
     *
     * @param iterable<array-key, string|UnitEnum>|string|UnitEnum $abilities
     */
    public function check(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool;

    /**
     * Determine if any one of the given abilities should be granted for the current user.
     *
     * @param iterable<array-key, string|UnitEnum>|string|UnitEnum $abilities
     */
    public function any(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool;

    /**
     * Determine if all of the given abilities should be denied for the current user.
     *
     * @param iterable<array-key, string|UnitEnum>|string|UnitEnum $abilities
     */
    public function none(iterable|UnitEnum|string $abilities, mixed $arguments = []): bool;

    /**
     * Determine if the given ability should be granted for the current user.
     *
     * @throws AuthorizationException
     */
    public function authorize(UnitEnum|string $ability, mixed $arguments = []): Response;

    /**
     * Inspect the user for the given ability.
     */
    public function inspect(UnitEnum|string $ability, mixed $arguments = []): Response;

    /**
     * Get the raw result from the authorization callback.
     *
     * @throws AuthorizationException
     */
    public function raw(string $ability, mixed $arguments = []): bool|Response|null;

    /**
     * Apply the policy's scope method to filter a query to authorized rows.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     *
     * @throws LogicException
     * @throws RuntimeException
     */
    public function scope(UnitEnum|string $ability, Builder $query): Builder;

    /**
     * Get a scalar boolean selection from the policy for per-row authorization.
     *
     * @param Builder<*>|class-string<Model>|Model $query
     *
     * @throws LogicException
     * @throws RuntimeException
     */
    public function select(UnitEnum|string $ability, Builder|Model|string $query): ExpressionContract|QueryBuilder;

    /**
     * Get a policy instance for a given class.
     */
    public function getPolicyFor(object|string $class): mixed;

    /**
     * Get a gate instance for the given user.
     */
    public function forUser(mixed $user): static;

    /**
     * Get all of the defined abilities.
     *
     * @return array<array-key, callable>
     */
    public function abilities(): array;

    /**
     * Get all of the defined policies.
     *
     * @return array<string, string>
     */
    public function policies(): array;
}
