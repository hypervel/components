<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Attributes;

use Attribute;
use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\RefreshDatabaseState;
use Hypervel\Testbench\Contracts\Attributes\Actionable;
use Hypervel\Testbench\Contracts\Attributes\AfterEach;
use Hypervel\Testbench\Contracts\Attributes\BeforeEach;

use function call_user_func;

/**
 * Calls a test method for database setup with deferred execution support.
 *
 * Resets RefreshDatabaseState before and after each test.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class DefineDatabase implements Actionable, AfterEach, BeforeEach
{
    /**
     * Construct a new attribute.
     */
    public function __construct(
        public readonly Closure|string $method,
        public readonly bool $defer = true
    ) {
    }

    /**
     * Handle the attribute before each test.
     */
    public function beforeEach(ApplicationContract $app): void
    {
        // A deferred callback can already have opened the non-coroutine test's transaction.
        if (! RefreshDatabaseState::$lazilyRefreshed) {
            ResetRefreshDatabaseState::run();
        }
    }

    /**
     * Handle the attribute after each test.
     */
    public function afterEach(ApplicationContract $app): void
    {
        ResetRefreshDatabaseState::run();
    }

    /**
     * Handle the attribute.
     */
    public function handle(ApplicationContract $app, Closure $action): ?Closure
    {
        $resolver = function () use ($app, $action) {
            call_user_func($action, $this->method, [$app]);
        };

        if ($this->defer === false) {
            $resolver();

            return null;
        }

        return $resolver;
    }
}
