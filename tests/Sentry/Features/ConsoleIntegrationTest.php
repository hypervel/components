<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry\Features;

use Hypervel\Console\Command;
use Hypervel\Console\Events\AfterExecute;
use Hypervel\Console\Events\BeforeExecute;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\QueryException;
use Hypervel\Events\Dispatcher;
use Hypervel\Sentry\Features\ConsoleIntegration;
use Hypervel\Tests\Sentry\TestCase;
use RuntimeException;
use Sentry\SentrySdk;
use Symfony\Component\Console\Input\ArgvInput;

class ConsoleIntegrationTest extends TestCase
{
    public function testCommandBreadcrumbIsRecordedWhenEnabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => true,
            'sentry.send_default_pii' => true,
        ]);

        $this->assertTrue($this->app->make('config')->boolean('sentry.breadcrumbs.command_info'));

        $baselineScope = $this->getCurrentSentryScope();
        $this->dispatchCommandStartEvent($command = new ConsoleIntegrationCommand, true);

        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertEquals('Starting Artisan command: test:command', $lastBreadcrumb->getMessage());
        $this->assertEquals('--foo=bar', $lastBreadcrumb->getMetadata()['input']);

        $unmatchedCommand = new ConsoleIntegrationCommand;
        $this->app->make(ConsoleIntegration::class)->afterExecute(new AfterExecute(
            $unmatchedCommand,
            null,
            $this->commandInput($unmatchedCommand, true),
            12,
        ));
        $lastBreadcrumb = $this->getLastSentryBreadcrumb();

        $this->assertSame(12, $lastBreadcrumb->getMetadata()['exit']);
        $this->assertSame('--foo=bar', $lastBreadcrumb->getMetadata()['input']);

        $this->dispatchCommandFinishEvent($command, exitCode: 12, withValue: true);

        $this->assertSame($baselineScope, $this->getCurrentSentryScope());
        $this->assertSame([], $this->getCurrentSentryBreadcrumbs());
    }

    public function testCommandBreadcrumbOmitsInputWhenPiiIsDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => true,
            'sentry.send_default_pii' => false,
        ]);

        $baselineScope = $this->getCurrentSentryScope();
        $this->dispatchCommandStartEvent($command = new ConsoleIntegrationCommand, true);

        $this->assertArrayNotHasKey('input', $this->getLastSentryBreadcrumb()->getMetadata());

        $unmatchedCommand = new ConsoleIntegrationCommand;
        $this->app->make(ConsoleIntegration::class)->afterExecute(new AfterExecute(
            $unmatchedCommand,
            null,
            $this->commandInput($unmatchedCommand, true),
            12,
        ));
        $metadata = $this->getLastSentryBreadcrumb()->getMetadata();

        $this->assertSame(12, $metadata['exit']);
        $this->assertArrayNotHasKey('input', $metadata);

        $this->dispatchCommandFinishEvent($command, exitCode: 12, withValue: true);

        $this->assertSame($baselineScope, $this->getCurrentSentryScope());
        $this->assertSame([], $this->getCurrentSentryBreadcrumbs());
    }

    public function testCommandBreadcrumbIncludesFilteredInputWithDataCollection(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => true,
            'sentry.send_default_pii' => false,
            'sentry.data_collection' => [],
        ]);

        $command = new DataCollectionConsoleIntegrationCommand;
        $input = new ArgvInput([
            'artisan', 'taylor', 'api-key-value',
            '--token=token-value', '--secret', 'secret-value', '-P', 'password-value',
            '--tag=a', '--tag=b', '-ab',
        ]);
        $input->bind($command->getDefinition());

        // Values equal to their defaults, such as the unused connection option, are left out
        $expectedInput = [
            'arguments' => ['name' => 'taylor', 'api_key' => '[Filtered]'],
            'options' => [
                'token' => '[Filtered]',
                'secret' => '[Filtered]',
                'password' => '[Filtered]',
                'tag' => ['a', 'b'],
                'alpha' => true,
                'beta' => true,
            ],
        ];

        $this->dispatchHypervelEvent(new BeforeExecute($command, $input));

        $this->assertSame(['input' => $expectedInput], $this->getLastSentryBreadcrumb()->getMetadata());

        // Another instance's completion leaves this command's scope, and so its breadcrumbs, in place
        $this->dispatchHypervelEvent(new AfterExecute(new DataCollectionConsoleIntegrationCommand, null, $input, 0));

        $this->assertSame(['exit' => 0, 'input' => $expectedInput], $this->getLastSentryBreadcrumb()->getMetadata());

        $this->dispatchHypervelEvent(new AfterExecute($command, null, $input, 0));
    }

    public function testCommandBreadcrumbIsNotRecordedWhenDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);

        $this->assertFalse($this->app->make('config')->boolean('sentry.breadcrumbs.command_info'));

        $command = new ConsoleIntegrationCommand;
        $this->dispatchCommandStartEvent($command);

        $this->assertEmpty($this->getCurrentSentryBreadcrumbs());

        $this->dispatchCommandFinishEvent($command);
    }

    public function testCommandScopesRemainBalancedWhenCommandsAreNested(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);
        $baselineScope = $this->getCurrentSentryScope();
        $outer = new ConsoleIntegrationCommand;
        $inner = new NestedConsoleIntegrationCommand;

        $this->dispatchCommandStartEvent($outer);
        $outerScope = $this->getCurrentSentryScope();
        $this->dispatchCommandStartEvent($inner);
        $innerScope = $this->getCurrentSentryScope();

        $this->assertNotSame($baselineScope, $outerScope);
        $this->assertNotSame($outerScope, $innerScope);

        $this->dispatchCommandFinishEvent($inner);
        $this->assertSame($outerScope, $this->getCurrentSentryScope());

        $this->dispatchCommandFinishEvent($outer);
        $this->assertSame($baselineScope, $this->getCurrentSentryScope());
    }

    public function testForkCannotReplaceTheParentsScopeForTheSameCommand(): void
    {
        $baseline = $this->getCurrentSentryScope();
        $command = new ConsoleIntegrationCommand;
        $this->dispatchCommandStartEvent($command);

        $child = Coroutine::fork(function () use ($command): void {
            $this->dispatchCommandStartEvent($command);
            $this->dispatchCommandFinishEvent($command);
        });
        Coroutine::join([$child], 1.0);

        $this->dispatchCommandFinishEvent($command);
        $this->assertSame($baseline, $this->getCurrentSentryScope());
    }

    public function testDuplicateCompletionDoesNotPopTheParentCommandScope(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);
        $baselineScope = $this->getCurrentSentryScope();
        $outer = new ConsoleIntegrationCommand;
        $inner = new NestedConsoleIntegrationCommand;

        $this->dispatchCommandStartEvent($outer);
        $outerScope = $this->getCurrentSentryScope();
        $this->dispatchCommandStartEvent($inner);

        $this->dispatchCommandFinishEvent($inner);
        $this->dispatchCommandFinishEvent($inner);

        $this->assertSame($outerScope, $this->getCurrentSentryScope());

        $this->dispatchCommandFinishEvent($outer);
        $this->assertSame($baselineScope, $this->getCurrentSentryScope());
    }

    public function testCommandCompletionOnlyPopsItsOwnedCurrentScope(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => true,
        ]);
        $baselineScope = $this->getCurrentSentryScope();
        $command = new ConsoleIntegrationCommand;

        $this->dispatchCommandStartEvent($command);
        $commandScope = $this->getCurrentSentryScope();
        $foreignScope = SentrySdk::getCurrentHub()->pushScope();

        $this->dispatchCommandFinishEvent($command);

        $this->assertSame($foreignScope, $this->getCurrentSentryScope());
        $this->assertSame(
            'Finished Artisan command: test:command',
            $this->getLastSentryBreadcrumb()?->getMessage(),
        );

        SentrySdk::getCurrentHub()->popScope();
        $this->assertSame($commandScope, $this->getCurrentSentryScope());

        $this->dispatchCommandFinishEvent($command);
        $this->assertSame($baselineScope, $this->getCurrentSentryScope());
    }

    public function testOuterCompletionDoesNotPopNestedScopeWhenInnerCompletionWasStopped(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);
        $baselineScope = $this->getCurrentSentryScope();
        $integration = $this->app->make(ConsoleIntegration::class);
        $dispatcher = new Dispatcher($this->app);
        $outer = new ConsoleIntegrationCommand;
        $inner = new NestedConsoleIntegrationCommand;
        $input = new ArgvInput(['artisan']);

        $dispatcher->listen(BeforeExecute::class, [$integration, 'beforeExecute']);
        $dispatcher->listen(AfterExecute::class, static function (AfterExecute $event) use ($inner): ?bool {
            return $event->command === $inner ? false : null;
        });
        $dispatcher->listen(AfterExecute::class, [$integration, 'afterExecute']);

        $dispatcher->dispatch(new BeforeExecute($outer, $input));
        $dispatcher->dispatch(new BeforeExecute($inner, $input));
        $innerScope = $this->getCurrentSentryScope();

        $dispatcher->dispatch(new AfterExecute($inner, null, $input, 0));
        $dispatcher->dispatch(new AfterExecute($outer, null, $input, 0));

        $this->assertSame($innerScope, $this->getCurrentSentryScope());

        $integration->afterExecute(new AfterExecute($inner, null, $input, 0));
        $integration->afterExecute(new AfterExecute($outer, null, $input, 0));
        $this->assertSame($baselineScope, $this->getCurrentSentryScope());
    }

    public function testCompletionWithoutAStartedCommandDoesNotPopTheCurrentScope(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);
        $scope = $this->getCurrentSentryScope();

        $this->dispatchCommandFinishEvent(new ConsoleIntegrationCommand);

        $this->assertSame($scope, $this->getCurrentSentryScope());
    }

    public function testUnnamedCommandCompletionDoesNotPopItsParentCommandScope(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);
        $baselineScope = $this->getCurrentSentryScope();
        $outer = new ConsoleIntegrationCommand;
        $inner = new UnnamedConsoleIntegrationCommand;

        $this->dispatchCommandStartEvent($outer);
        $outerScope = $this->getCurrentSentryScope();

        $this->dispatchCommandStartEvent($inner);
        $this->dispatchCommandFinishEvent($inner);

        $this->assertSame($outerScope, $this->getCurrentSentryScope());

        $this->dispatchCommandFinishEvent($outer);
        $this->assertSame($baselineScope, $this->getCurrentSentryScope());
    }

    public function testStoppedStartEventDoesNotLetCompletionPopItsParentCommandScope(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => false,
        ]);
        $baselineScope = $this->getCurrentSentryScope();
        $integration = $this->app->make(ConsoleIntegration::class);
        $outer = new ConsoleIntegrationCommand;
        $inner = new NestedConsoleIntegrationCommand;
        $input = new ArgvInput(['artisan', '--foo=bar']);

        $integration->beforeExecute(new BeforeExecute($outer, $input));
        $outerScope = $this->getCurrentSentryScope();

        $dispatcher = new Dispatcher($this->app);
        $dispatcher->listen(BeforeExecute::class, static fn (): bool => false);
        $dispatcher->listen(BeforeExecute::class, [$integration, 'beforeExecute']);
        $dispatcher->dispatch(new BeforeExecute($inner, $input));

        $integration->afterExecute(new AfterExecute($inner, null, $input, 0));

        $this->assertSame($outerScope, $this->getCurrentSentryScope());

        $integration->afterExecute(new AfterExecute($outer, null, $input, 0));
        $this->assertSame($baselineScope, $this->getCurrentSentryScope());
    }

    public function testThrowableExitCodeUsesSymfonyConsoleErrorRules(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.breadcrumbs.command_info' => true,
        ]);
        $command = new ConsoleIntegrationCommand;
        $integration = $this->app->make(ConsoleIntegration::class);
        $input = new ArgvInput(['artisan', '--foo=bar']);

        $integration->afterExecute(new AfterExecute($command, null, $input, 12));
        $this->assertSame(12, $this->getLastSentryBreadcrumb()?->getMetadata()['exit']);

        $integration->afterExecute(new AfterExecute($command, new RuntimeException('failed', 17), $input, 0));
        $this->assertSame(17, $this->getLastSentryBreadcrumb()?->getMetadata()['exit']);

        $queryException = new QueryException(null, 'select * from missing', [], new StringCodeConsoleException);
        $integration->afterExecute(new AfterExecute($command, $queryException, $input, 0));
        $this->assertSame(Command::FAILURE, $this->getLastSentryBreadcrumb()?->getMetadata()['exit']);
    }

    /**
     * Dispatch the event raised before the command is handled.
     */
    private function dispatchCommandStartEvent(Command $command, bool $withValue = false): void
    {
        $this->dispatchHypervelEvent(new BeforeExecute(
            $command,
            $this->commandInput($command, $withValue),
        ));
    }

    /**
     * Dispatch the event raised after the command is executed.
     */
    private function dispatchCommandFinishEvent(
        Command $command,
        ?RuntimeException $throwable = null,
        int $exitCode = 0,
        bool $withValue = false,
    ): void {
        $this->dispatchHypervelEvent(new AfterExecute(
            $command,
            $throwable,
            $this->commandInput($command, $withValue),
            $exitCode,
        ));
    }

    /**
     * Create console input bound to the command's definition.
     */
    private function commandInput(Command $command, bool $withValue = false): ArgvInput
    {
        $input = new ArgvInput($withValue ? ['artisan', '--foo=bar'] : ['artisan']);
        $input->bind($command->getDefinition());

        return $input;
    }
}

class ConsoleIntegrationCommand extends Command
{
    protected ?string $signature = 'test:command {--foo=}';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class NestedConsoleIntegrationCommand extends Command
{
    protected ?string $signature = 'test:nested';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class DataCollectionConsoleIntegrationCommand extends Command
{
    protected ?string $signature = 'test:data-collection {name} {api_key?} {--token=} {--secret=} {--P|password=} {--tag=*} {--a|alpha} {--b|beta} {--connection=dsn-with-credentials}';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class UnnamedConsoleIntegrationCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class StringCodeConsoleException extends RuntimeException
{
    /**
     * Create an exception with a string code, like PDO errors.
     */
    public function __construct()
    {
        parent::__construct('failed');

        $this->code = '42S02';
    }
}
