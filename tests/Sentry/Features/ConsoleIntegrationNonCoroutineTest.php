<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Features;

use Hypervel\Console\Command;
use Hypervel\Console\Events\AfterExecute;
use Hypervel\Console\Events\BeforeExecute;
use Hypervel\Tests\Sentry\TestCase;
use Symfony\Component\Console\Input\ArgvInput;

class ConsoleIntegrationNonCoroutineTest extends TestCase
{
    protected bool $runTestsInCoroutine = false;

    public function testCommandScopeIsBalancedOutsideACoroutine(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);
        $scope = $this->getCurrentSentryScope();
        $command = new NonCoroutineConsoleIntegrationCommand;
        $input = new ArgvInput(['artisan']);

        $this->dispatchHypervelEvent(new BeforeExecute($command, $input));
        $this->assertNotSame($scope, $this->getCurrentSentryScope());

        $this->dispatchHypervelEvent(new AfterExecute($command, null, $input, 0));
        $this->assertSame($scope, $this->getCurrentSentryScope());
    }

    public function testUnnamedCommandCompletionDoesNotPopItsParentScopeOutsideACoroutine(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);
        $baselineScope = $this->getCurrentSentryScope();
        $outer = new NonCoroutineConsoleIntegrationCommand;
        $inner = new NonCoroutineUnnamedConsoleIntegrationCommand;
        $input = new ArgvInput(['artisan']);

        $this->dispatchHypervelEvent(new BeforeExecute($outer, $input));
        $outerScope = $this->getCurrentSentryScope();

        $this->dispatchHypervelEvent(new BeforeExecute($inner, $input));
        $this->dispatchHypervelEvent(new AfterExecute($inner, null, $input, 0));

        $this->assertSame($outerScope, $this->getCurrentSentryScope());

        $this->dispatchHypervelEvent(new AfterExecute($outer, null, $input, 0));
        $this->assertSame($baselineScope, $this->getCurrentSentryScope());
    }
}

class NonCoroutineConsoleIntegrationCommand extends Command
{
    protected ?string $signature = 'test:non-coroutine';

    protected bool $coroutine = false;

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class NonCoroutineUnnamedConsoleIntegrationCommand extends Command
{
    protected bool $coroutine = false;

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}
