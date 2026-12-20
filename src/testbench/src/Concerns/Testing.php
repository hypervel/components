<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Concerns;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Testing\DatabaseTransactions;
use Hypervel\Foundation\Testing\LazilyRefreshDatabase;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Throwable;

/**
 * Composes the Testbench testing concerns into a single upstream-facing trait.
 *
 * Hypervel's base testing lifecycle already owns application refresh and
 * callback execution, so this trait primarily restores the upstream public
 * surface and concern grouping.
 *
 * @api
 */
trait Testing
{
    use CreatesApplication;
    use HandlesAssertions;
    use HandlesAttributes;
    use HandlesDatabases;
    use HandlesRoutes;
    use InteractsWithMigrations;
    use InteractsWithPHPUnit;
    use InteractsWithTestCase;

    /**
     * Reload the application instance.
     *
     * @api
     */
    protected function reloadApplication(): void
    {
        // Restart the database hooks without repeating the test's setUpInCoroutine or tearDownInCoroutine.
        $databaseTrait = null;

        if (Coroutine::inCoroutine() && $this->runsTestsInCoroutine() && $this->shouldBootFrameworkForTest()) {
            $uses = static::cachedUsesForTestCase();
            $trait = $uses[LazilyRefreshDatabase::class] ?? $uses[RefreshDatabase::class] ?? $uses[DatabaseTransactions::class] ?? null;
            $databaseTrait = $trait === null ? null : class_basename($trait);
        }

        $exception = null;

        try {
            if ($databaseTrait !== null && $this->app !== null) {
                $this->{'tearDown' . $databaseTrait . 'InCoroutine'}();
            }
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        try {
            $this->tearDownTheTestbenchEnvironment();
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }

        $this->setUpTheTestbenchEnvironment();

        if ($databaseTrait !== null) {
            $this->{'setUp' . $databaseTrait . 'InCoroutine'}();
        }
    }
}
