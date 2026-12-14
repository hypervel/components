<?php

declare(strict_types=1);

use Hypervel\Contracts\Auth\Access\Gate;
use Hypervel\Contracts\Auth\StatefulGuard;
use Hypervel\Contracts\Auth\UserProvider;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Gate as GateFacade;
use stdClass;

use function PHPStan\Testing\assertType;

/**
 * Check Auth contract generic, variance, and PHPDoc shape types.
 *
 * @param Builder<Post> $postQuery
 * @param Builder<*> $openQuery
 */
function assertAuthContractTypes(
    StatefulGuard $statefulGuard,
    UserProvider $userProvider,
    Gate $gate,
    Builder $postQuery,
    Builder $openQuery,
    Post $post,
): void {
    // Documented closure query conditions inside credentials use integer array keys.
    $statefulGuard->attempt(['email' => 'a@example.com', static fn (Builder $query) => $query]);
    Auth::attempt(['email' => 'a@example.com', static fn (Builder $query) => $query]);
    $userProvider->retrieveByCredentials(['email' => 'a@example.com', static fn (Builder $query) => $query]);

    // User-narrowed callbacks must remain accepted by StatefulGuard::attemptWhen().
    $statefulGuard->attemptWhen(['email' => 'a@example.com'], static fn (User $user): bool => true);
    $statefulGuard->attemptWhen(['email' => 'a@example.com'], [static fn (User $user): bool => true]);

    // Gate PHPDoc shapes, invariant Builder<TModel> preservation, and open Builder input.
    $gate->define('edit', [stdClass::class, 'handle']);
    $gate->resource('posts', stdClass::class, ['view' => 'view']);
    assertType('array<callable(): mixed>', $gate->abilities());
    assertType('array<string, string>', $gate->policies());
    assertType('Hypervel\Database\Eloquent\Builder<Post>', $gate->scope('view', $postQuery));
    assertType('Hypervel\Database\Eloquent\Builder<Post>', GateFacade::scope('view', $postQuery));
    $gate->select('view', $postQuery);
    $gate->select('view', $openQuery);
    $gate->select('view', Post::class);
    $gate->select('view', $post);
}
