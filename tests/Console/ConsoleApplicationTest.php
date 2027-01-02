<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console;

use Hypervel\Console\Application as ConsoleApplication;
use Hypervel\Console\Attributes\Aliases;
use Hypervel\Console\Command;
use Hypervel\Console\ContainerCommandLoader;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Events\Dispatcher as EventsDispatcher;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Console\Fixtures\FakeCommandWithArrayInputPrompting;
use Hypervel\Tests\Console\Fixtures\FakeCommandWithInputPrompting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function Hypervel\Coroutine\parallel;
use function json_decode;
use function usleep;

class ConsoleApplicationTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Create a console application for command resolution.
     */
    private function createApp(?Application $container = null): ConsoleApplication
    {
        $container ??= $this->createStub(Application::class);
        $dispatcher = new EventsDispatcher($container);

        return new ConsoleApplication($container, $dispatcher, '1.0');
    }

    /**
     * Read the protected commandMap property without triggering lazy resolution.
     */
    private function getCommandMap(ConsoleApplication $app): array
    {
        return (new ReflectionProperty(ConsoleApplication::class, 'commandMap'))->getValue($app);
    }

    // ---------------------------------------------------------------
    // Lazy command discovery
    // ---------------------------------------------------------------

    public function testResolveLazilyRegistersCommandWithAsCommandAttribute(): void
    {
        $app = $this->createApp();

        $result = $app->resolve(StubAttributedCommand::class);

        $this->assertNull($result);
        $this->assertArrayHasKey('test:attributed', $this->getCommandMap($app));
    }

    public function testResolveLazilyRegistersCommandWithSignatureProperty(): void
    {
        $app = $this->createApp();

        $result = $app->resolve(StubSignatureCommand::class);

        $this->assertNull($result);
        $this->assertArrayHasKey('test:signed', $this->getCommandMap($app));
    }

    public function testLazyDiscoveryRejectsAnAliasesAttributeOnASignedCommand(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('$aliases');

        $this->createApp()->resolve(StubAliasesAttributeCommand::class);
    }

    public function testResolveLazilyRegistersCommandWithNameProperty(): void
    {
        $app = $this->createApp();

        $result = $app->resolve(StubNamedCommand::class);

        $this->assertNull($result);
        $this->assertArrayHasKey('test:named', $this->getCommandMap($app));
    }

    public function testResolveRegistersAllPipeAliases(): void
    {
        $app = $this->createApp($this->app);
        $app->resolve(StubChildAliasedCommand::class);
        $app->setContainerCommandLoader();

        $map = $this->getCommandMap($app);
        $this->assertArrayHasKey('test:primary', $map);
        $this->assertArrayHasKey('test:alias', $map);
        $this->assertArrayHasKey('test:extra', $map);

        $command = $app->get('test:alias');
        $this->assertSame($command, $app->get('test:extra'));
        $this->assertSame($command, $app->get('test:primary'));
    }

    public function testResolveAddsCommandViaApplicationResolution(): void
    {
        $command = new SymfonyCommand('test:dynamic');
        $container = $this->createMock(Application::class);
        $container->expects($this->once())
            ->method('make')
            ->with(StubDynamicCommand::class)
            ->willReturn($command);

        $artisan = $this->createApp($container);
        $result = $artisan->resolve(StubDynamicCommand::class);

        $this->assertSame($command, $result);
        $this->assertSame($command, $artisan->get('test:dynamic'));
        $this->assertArrayNotHasKey('test:dynamic', $this->getCommandMap($artisan));
    }

    public function testEmptyNameDefaultFallsBackToTheConstructorName(): void
    {
        $app = $this->createApp($this->app);
        $app->resolve(StubEmptyNameCommand::class);
        $app->setContainerCommandLoader();

        $this->assertInstanceOf(StubEmptyNameCommand::class, $app->get('test:constructor'));
    }

    public function testHiddenSymfonyCommandResolvesByAliasBeforeItsPrimaryName(): void
    {
        $app = $this->createApp($this->app);
        $app->resolve(StubHiddenSymfonyCommand::class);
        $app->setContainerCommandLoader();

        $map = $this->getCommandMap($app);
        $this->assertArrayNotHasKey('', $map);
        $this->assertArrayHasKey('test:hidden', $map);
        $this->assertArrayHasKey('test:hidden-alias', $map);

        $command = $app->get('test:hidden-alias');
        $this->assertTrue($command->isHidden());
        $this->assertSame($command, $app->get('test:hidden'));
    }

    public function testResolveEagerlyAddsCommandInstance(): void
    {
        $app = $this->createApp($this->app);

        $command = new StubAttributedCommand;
        $result = $app->resolve($command);

        $this->assertSame($command, $result);
        $this->assertSame($command, $app->get('test:attributed'));
    }

    public function testResolveCommandsAcceptsOneArray(): void
    {
        $app = $this->createApp();

        $app->resolveCommands([
            StubAttributedCommand::class,
            StubSignatureCommand::class,
        ]);

        $map = $this->getCommandMap($app);
        $this->assertArrayHasKey('test:attributed', $map);
        $this->assertArrayHasKey('test:signed', $map);
    }

    public function testResolveCommandsAcceptsMultipleScalarCommands(): void
    {
        $app = $this->createApp();

        $app->resolveCommands(
            StubAttributedCommand::class,
            StubSignatureCommand::class,
        );

        $map = $this->getCommandMap($app);
        $this->assertArrayHasKey('test:attributed', $map);
        $this->assertArrayHasKey('test:signed', $map);
    }

    public function testResolveCommandsAcceptsMixedAndMultipleArrays(): void
    {
        $app = $this->createApp();

        $app->resolveCommands(
            [StubAttributedCommand::class],
            StubSignatureCommand::class,
            [StubNamedCommand::class, StubLateCommand::class],
        );

        $map = $this->getCommandMap($app);
        $this->assertArrayHasKey('test:attributed', $map);
        $this->assertArrayHasKey('test:signed', $map);
        $this->assertArrayHasKey('test:named', $map);
        $this->assertArrayHasKey('test:late', $map);
    }

    // ---------------------------------------------------------------
    // Loader refresh
    // ---------------------------------------------------------------

    public function testResolveRefreshesLoaderWhenAlreadySet(): void
    {
        $app = $this->createApp();
        $app->setContainerCommandLoader();

        // Loader was set with an empty commandMap.
        $loaderBefore = $this->getCommandLoader($app);
        $this->assertFalse($loaderBefore->has('test:late'));

        // Resolve a new lazy command after the loader was set.
        $app->resolve(StubLateCommand::class);

        // The loader should have been refreshed with the new entry.
        $loaderAfter = $this->getCommandLoader($app);
        $this->assertTrue($loaderAfter->has('test:late'));
        $this->assertNotSame($loaderBefore, $loaderAfter);
    }

    public function testResolveDoesNotRefreshLoaderWhenNotYetSet(): void
    {
        $app = $this->createApp();

        // No setContainerCommandLoader() — the commandLoaderSet flag is false.
        $app->resolve(StubSignatureCommand::class);

        $this->assertArrayHasKey('test:signed', $this->getCommandMap($app));
        // The loader wasn't set, so no refresh happened (no loader to check).
        $this->assertNull($this->getCommandLoader($app));
    }

    // ---------------------------------------------------------------
    // add (container propagation)
    // ---------------------------------------------------------------

    public function testAddSetsHypervelInstance(): void
    {
        $artisan = $this->getMockConsole(['addToParent']);

        $command = Double::for(Command::class)->strict();
        $command->expects('setHypervel')->with(Argument::type(Application::class));
        $artisan->expects($this->once())->method('addToParent')->with($command)->willReturn($command);

        $result = $artisan->add($command);

        $this->assertSame($command, $result);
    }

    public function testHypervelNotSetOnSymfonyCommands(): void
    {
        $artisan = $this->getMockConsole(['addToParent']);

        $command = new SymfonyCommand('foo');
        $artisan->expects($this->once())->method('addToParent')->with($command)->willReturn($command);

        $result = $artisan->add($command);

        $this->assertSame($command, $result);
    }

    // ---------------------------------------------------------------
    // Alias resolution via AsCommand attribute and $aliases property
    // ---------------------------------------------------------------

    public function testResolvingCommandsWithAliasViaAttribute(): void
    {
        $app = $this->createApp($this->app);
        $app->resolve(StubCommandWithAttributeAlias::class);
        $app->setContainerCommandLoader();

        $this->assertInstanceOf(StubCommandWithAttributeAlias::class, $app->get('alias-test:attr'));
        $this->assertInstanceOf(StubCommandWithAttributeAlias::class, $app->get('alias-test:attr-alias'));
        $this->assertArrayHasKey('alias-test:attr', $app->all());
        $this->assertArrayHasKey('alias-test:attr-alias', $app->all());
    }

    public function testResolvingCommandsWithAliasViaProperty(): void
    {
        $app = $this->createApp($this->app);
        $app->resolve(StubCommandWithPropertyAlias::class);
        $app->setContainerCommandLoader();

        $this->assertInstanceOf(StubCommandWithPropertyAlias::class, $app->get('alias-test:prop'));
        $this->assertInstanceOf(StubCommandWithPropertyAlias::class, $app->get('alias-test:prop-alias'));
        $this->assertArrayHasKey('alias-test:prop', $app->all());
        $this->assertArrayHasKey('alias-test:prop-alias', $app->all());
    }

    public function testResolveRegistersPropertyAliasesInCommandMap(): void
    {
        $app = $this->createApp();

        $app->resolve(StubCommandWithPropertyAlias::class);

        $map = $this->getCommandMap($app);
        $this->assertArrayHasKey('alias-test:prop', $map);
        $this->assertArrayHasKey('alias-test:prop-alias', $map);
    }

    public function testPropertyAliasResolvesDirectlyWithoutPrimaryName(): void
    {
        $app = $this->createApp($this->app);
        $app->resolve(StubCommandWithPropertyAlias::class);
        $app->setContainerCommandLoader();

        // Access alias DIRECTLY — never resolve the primary name first.
        $this->assertInstanceOf(StubCommandWithPropertyAlias::class, $app->get('alias-test:prop-alias'));
    }

    public function testSignatureCommandWithAliasesResolvesDirectlyByAlias(): void
    {
        $app = $this->createApp($this->app);
        $app->resolve(StubSignatureWithAliasCommand::class);
        $app->setContainerCommandLoader();

        // Access alias DIRECTLY — never resolve the primary name first.
        $this->assertInstanceOf(StubSignatureWithAliasCommand::class, $app->get('test:signed-alias'));
    }

    #[TestWith(['horizon:install', 'vendor:publish --tag=horizon-config'])]
    #[TestWith(['event:generate', 'make:listener'])]
    #[TestWith(['cache:redis-doctor', 'php artisan doctor'])]
    #[TestWith(['cache:redis-benchmark', 'tests/Benchmarks/Cache/README.md'])]
    public function testRemovedCommandsExplainTheReplacementWithoutSuggestingOtherCommands(string $name, string $hint): void
    {
        $artisan = $this->createApp($this->app);
        $artisan->addCommand(new SymfonyCommand('cache:clear'));
        $output = new BufferedOutput;

        foreach ([
            fn () => $artisan->run(new ArgvInput(['artisan', $name, '--no-interaction']), $output),
            fn () => $artisan->run(new ArgvInput(['artisan', 'help', $name]), $output),
            fn () => $artisan->get($name),
            fn () => $artisan->call($name),
        ] as $lookup) {
            try {
                $lookup();
                $this->fail("Expected a missing command error for {$name}.");
            } catch (CommandNotFoundException $exception) {
                $this->assertStringContainsString($hint, $exception->getMessage());
                $this->assertSame([], $exception->getAlternatives());
            }
        }
    }

    public function testApplicationCanRegisterItsOwnCommandUnderARemovedName(): void
    {
        $artisan = $this->createApp($this->app);
        $artisan->addCommand((new SymfonyCommand('cache:redis-doctor'))->setCode(static fn (): int => 7));

        $this->assertSame(7, $artisan->call('cache:redis-doctor'));
    }

    public function testAShortenedCommandNameNamesTheCommandWithoutRunningIt(): void
    {
        $artisan = $this->createApp($this->app);
        $runs = 0;
        $artisan->addCommand(
            (new SymfonyCommand('queue:flush'))
                ->setAliases(['queue:empty'])
                ->setCode(static function () use (&$runs): int {
                    ++$runs;

                    return 0;
                })
        );

        try {
            $artisan->run(new ArgvInput(['artisan', 'queue:fl']), new BufferedOutput);
            $this->fail('Expected a missing command error for queue:fl.');
        } catch (CommandNotFoundException $exception) {
            $this->assertStringContainsString('queue:flush', $exception->getMessage());
            $this->assertSame([], $exception->getAlternatives());
        }

        $this->assertSame(0, $runs);

        $artisan->run(new ArgvInput(['artisan', 'queue:flush']), new BufferedOutput);
        $artisan->run(new ArgvInput(['artisan', 'queue:empty']), new BufferedOutput);

        $this->assertSame(2, $runs);
    }

    public function testResolvingCommandsWithNoAliasViaAttribute(): void
    {
        $artisan = $this->createApp($this->app);
        $artisan->resolve(StubAttributedCommand::class);
        $artisan->setContainerCommandLoader();

        $this->assertInstanceOf(StubAttributedCommand::class, $artisan->get('test:attributed'));

        try {
            $artisan->get('some-nonexistent-alias');
            $this->fail();
        } catch (Throwable $e) {
            $this->assertInstanceOf(CommandNotFoundException::class, $e);
        }

        $this->assertArrayHasKey('test:attributed', $artisan->all());
        $this->assertArrayNotHasKey('some-nonexistent-alias', $artisan->all());
    }

    public function testResolvingCommandsWithNoAliasViaProperty(): void
    {
        $artisan = $this->createApp($this->app);
        $artisan->resolve(StubCommandWithoutPropertyAlias::class);
        $artisan->setContainerCommandLoader();

        $this->assertInstanceOf(StubCommandWithoutPropertyAlias::class, $artisan->get('alias-test:no-alias'));

        try {
            $artisan->get('some-nonexistent-alias');
            $this->fail();
        } catch (Throwable $e) {
            $this->assertInstanceOf(CommandNotFoundException::class, $e);
        }

        $this->assertArrayHasKey('alias-test:no-alias', $artisan->all());
        $this->assertArrayNotHasKey('some-nonexistent-alias', $artisan->all());
    }

    // ---------------------------------------------------------------
    // Application::call()
    // ---------------------------------------------------------------

    public function testCallFullyStringCommandLine(): void
    {
        $app = $this->createApp($this->app);

        $codeOfCallingArrayInput = $app->call('help', [
            '--raw' => true,
            '--format' => 'txt',
            '--no-interaction' => true,
            '--env' => 'testing',
        ]);

        $outputOfCallingArrayInput = $app->output();

        $codeOfCallingStringInput = $app->call(
            'help --raw --format=txt --no-interaction --env=testing'
        );

        $outputOfCallingStringInput = $app->output();

        $this->assertSame($codeOfCallingArrayInput, $codeOfCallingStringInput);
        $this->assertSame($outputOfCallingArrayInput, $outputOfCallingStringInput);
    }

    // ---------------------------------------------------------------
    // PromptsForMissingInput
    // ---------------------------------------------------------------

    public function testCommandInputPromptsWhenRequiredArgumentIsMissing(): void
    {
        $artisan = $this->createApp($this->app);
        $output = new BufferedOutput;

        $artisan->addCommands([$command = new FakeCommandWithInputPrompting]);
        $command->setHypervel($this->app);

        $exitCode = $artisan->call('fake-command-for-testing', [], $output);

        $this->assertSame(0, $exitCode);
        $this->assertSame(['prompted' => true, 'name' => 'foo'], json_decode($output->fetch(), true));
    }

    public function testCommandInputDoesntPromptWhenRequiredArgumentIsPassed(): void
    {
        $artisan = $this->createApp($this->app);
        $output = new BufferedOutput;

        $artisan->addCommands([new FakeCommandWithInputPrompting]);

        $exitCode = $artisan->call('fake-command-for-testing', [
            'name' => 'foo',
        ], $output);

        $this->assertSame(0, $exitCode);
        $this->assertSame(['prompted' => false, 'name' => 'foo'], json_decode($output->fetch(), true));
    }

    public function testCommandInputPromptsWhenRequiredArgumentsAreMissing(): void
    {
        $artisan = $this->createApp($this->app);
        $output = new BufferedOutput;

        $artisan->addCommands([$command = new FakeCommandWithArrayInputPrompting]);
        $command->setHypervel($this->app);

        $exitCode = $artisan->call('fake-command-for-testing-array', [], $output);

        $this->assertSame(0, $exitCode);
        $this->assertSame(['prompted' => true, 'names' => ['foo']], json_decode($output->fetch(), true));
    }

    public function testCommandInputDoesntPromptWhenRequiredArgumentsArePassed(): void
    {
        $artisan = $this->createApp($this->app);
        $output = new BufferedOutput;

        $artisan->addCommands([new FakeCommandWithArrayInputPrompting]);

        $exitCode = $artisan->call('fake-command-for-testing-array', [
            'names' => ['foo', 'bar', 'baz'],
        ], $output);

        $this->assertSame(0, $exitCode);
        $this->assertSame(['prompted' => false, 'names' => ['foo', 'bar', 'baz']], json_decode($output->fetch(), true));
    }

    public function testCallMethodCanCallArtisanCommandUsingCommandClassObject(): void
    {
        $artisan = $this->createApp($this->app);
        $output = new BufferedOutput;

        $artisan->addCommands([$command = new FakeCommandWithInputPrompting]);
        $command->setHypervel($this->app);

        $exitCode = $artisan->call($command, [], $output);

        $this->assertSame(0, $exitCode);
        $this->assertSame(['prompted' => true, 'name' => 'foo'], json_decode($output->fetch(), true));
    }

    public function testCallMethodCanCallPlainSymfonyCommandInstance(): void
    {
        $artisan = $this->createApp($this->app);
        $output = new BufferedOutput;

        $command = (new SymfonyCommand('plain:command'))->setCode(function (InputInterface $input, OutputInterface $output): int {
            $output->write('ran');

            return 0;
        });
        $artisan->addCommands([$command]);

        $exitCode = $artisan->call($command, [], $output);

        $this->assertSame(0, $exitCode);
        $this->assertSame('ran', $output->fetch());
    }

    public function testSequentialCallsUseFreshCommandInstances(): void
    {
        $recorder = new StubCommandExecutionRecorder;
        $this->app->instance(StubCommandExecutionRecorder::class, $recorder);

        $artisan = $this->createApp($this->app);
        $artisan->resolve(StubExecutionIdentityCommand::class);
        $artisan->setContainerCommandLoader();

        $this->assertSame(0, $artisan->call('test:execution-identity'));
        $this->assertSame(0, $artisan->call('test:execution-identity'));
        $this->assertCount(2, $recorder->commands);
        $this->assertNotSame($recorder->commands[0], $recorder->commands[1]);
    }

    public function testConcurrentCallsUseIsolatedCommandInstances(): void
    {
        $artisan = $this->createApp($this->app);
        $artisan->resolve(StubStatefulCommand::class);
        $artisan->setContainerCommandLoader();

        $outputA = new BufferedOutput;
        $outputB = new BufferedOutput;

        [$exitCodeA, $exitCodeB] = parallel([
            fn (): int => $artisan->call('test:stateful', [
                'value' => 'alpha',
                '--sleep' => 5000,
            ], $outputA),
            function () use ($artisan, $outputB): int {
                usleep(2500);

                return $artisan->call('test:stateful', [
                    'value' => 'bravo',
                    '--sleep' => 0,
                ], $outputB);
            },
        ]);

        $this->assertSame(0, $exitCodeA);
        $this->assertSame(0, $exitCodeB);
        $this->assertSame("alpha\n", $outputA->fetch());
        $this->assertSame("bravo\n", $outputB->fetch());
    }

    public function testConcurrentNestedCallsUseIsolatedCommandInstances(): void
    {
        $artisan = $this->createApp($this->app);
        $artisan->resolve(StubNestedCallerCommand::class);
        $artisan->resolve(StubStatefulCommand::class);
        $artisan->setContainerCommandLoader();

        $outputA = new BufferedOutput;
        $outputB = new BufferedOutput;

        [$exitCodeA, $exitCodeB] = parallel([
            fn (): int => $artisan->call('test:nested-caller', [
                'value' => 'alpha',
                '--sleep' => 5000,
            ], $outputA),
            function () use ($artisan, $outputB): int {
                usleep(2500);

                return $artisan->call('test:nested-caller', [
                    'value' => 'bravo',
                    '--sleep' => 0,
                ], $outputB);
            },
        ]);

        $this->assertSame(0, $exitCodeA);
        $this->assertSame(0, $exitCodeB);
        $this->assertSame("alpha\n", $outputA->fetch());
        $this->assertSame("bravo\n", $outputB->fetch());
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Read the private commandLoader property from Symfony's Application.
     */
    private function getCommandLoader(ConsoleApplication $app): ?ContainerCommandLoader
    {
        // Access the commandLoader via Symfony's private property.
        $reflection = new ReflectionProperty(SymfonyApplication::class, 'commandLoader');

        return $reflection->getValue($app);
    }

    /**
     * Create a mock Application with specific methods overridden.
     */
    private function getMockConsole(array $methods): ConsoleApplication
    {
        $app = Double::for(Application::class, override: true)->strict();
        $app->allows('getProviders')->with(ServiceProvider::class)->returns([]);
        $events = new EventsDispatcher;

        return $this->getMockBuilder(ConsoleApplication::class)
            ->onlyMethods($methods)
            ->setConstructorArgs([$app->instance(), $events, '1.0'])
            ->getMock();
    }
}

// -- Test stub commands ---------------------------------------------------

#[AsCommand(name: 'test:attributed')]
class StubAttributedCommand extends SymfonyCommand
{
}

class StubSignatureCommand extends Command
{
    protected ?string $signature = 'test:signed {--option}';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

#[Aliases(['test:alias'])]
class StubAliasesAttributeCommand extends Command
{
    protected ?string $signature = 'test:primary {--option}';
}

class StubNamedCommand extends Command
{
    protected ?string $name = 'test:named';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class StubAliasedCommand extends Command
{
    protected ?string $name = 'test:primary|test:alias';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class StubChildAliasedCommand extends StubAliasedCommand
{
    protected array $aliases = ['test:extra'];
}

/**
 * Command whose name can only be determined at construction time.
 */
class StubDynamicCommand extends SymfonyCommand
{
    /**
     * Create a command with a dynamically assigned name.
     */
    public function __construct()
    {
        parent::__construct('test:dynamic');
    }
}

class StubEmptyNameCommand extends Command
{
    protected ?string $name = '';

    /**
     * Set the command name at construction.
     */
    public function __construct()
    {
        parent::__construct('test:constructor');
    }
}

#[AsCommand(name: 'test:hidden', aliases: ['test:hidden-alias'], hidden: true)]
class StubHiddenSymfonyCommand extends SymfonyCommand
{
}

class StubLateCommand extends Command
{
    protected ?string $name = 'test:late';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

#[AsCommand(name: 'alias-test:attr', aliases: ['alias-test:attr-alias'])]
class StubCommandWithAttributeAlias extends SymfonyCommand
{
}

class StubCommandWithPropertyAlias extends Command
{
    protected ?string $name = 'alias-test:prop';

    protected array $aliases = ['alias-test:prop-alias'];

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class StubCommandWithoutPropertyAlias extends Command
{
    protected ?string $name = 'alias-test:no-alias';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class StubSignatureWithAliasCommand extends Command
{
    protected ?string $signature = 'test:signed-primary {--option}';

    protected array $aliases = ['test:signed-alias'];

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class StubStatefulCommand extends Command
{
    protected ?string $signature = 'test:stateful {value} {--sleep=0}';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        usleep((int) $this->option('sleep'));

        $this->line((string) $this->argument('value'));

        return self::SUCCESS;
    }
}

class StubExecutionIdentityCommand extends Command
{
    protected ?string $name = 'test:execution-identity';

    /**
     * Create a command that records each execution instance.
     */
    public function __construct(private readonly StubCommandExecutionRecorder $recorder)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->recorder->commands[] = $this;

        return self::SUCCESS;
    }
}

class StubCommandExecutionRecorder
{
    /**
     * @var list<StubExecutionIdentityCommand>
     */
    public array $commands = [];
}

class StubNestedCallerCommand extends Command
{
    protected ?string $signature = 'test:nested-caller {value} {--sleep=0}';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        return $this->call('test:stateful', [
            'value' => $this->argument('value'),
            '--sleep' => $this->option('sleep'),
        ]);
    }
}
