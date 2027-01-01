<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console;

use Closure;
use Hypervel\Console\Attributes\Aliases;
use Hypervel\Console\Attributes\Description;
use Hypervel\Console\Attributes\Help;
use Hypervel\Console\Attributes\Hidden;
use Hypervel\Console\Attributes\Signature;
use Hypervel\Console\Attributes\Usage;
use Hypervel\Console\Command;
use Hypervel\Console\CommandInput;
use Hypervel\Console\Events\AfterExecute;
use Hypervel\Console\ManuallyFailedException;
use Hypervel\Console\OutputStyle;
use Hypervel\Console\View\Components\Factory;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\SignalRegistry;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\ClassInvoker;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Console\Concerns\CreatesAnsweredOutputStyles;
use Hypervel\Tests\Console\Fixtures\Commands\DefaultSwooleFlagsCommand;
use Hypervel\Tests\Console\Fixtures\Commands\FooCommand;
use Hypervel\Tests\Console\Fixtures\Commands\FooExceptionCommand;
use Hypervel\Tests\Console\Fixtures\Commands\FooExitCommand;
use Hypervel\Tests\Console\Fixtures\Commands\FooProhibitableCommand;
use Hypervel\Tests\Console\Fixtures\Commands\FooTraitCommand;
use Hypervel\Tests\Console\Fixtures\Commands\SwooleFlagsCommand;
use Hypervel\Tests\Console\Fixtures\Commands\Traits\Foo;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;

use function explode;
use function mb_strwidth;
use function str_repeat;

enum CommandInputType: string
{
    case Foo = 'foo';
}

class CommandTest extends TestCase
{
    use CreatesAnsweredOutputStyles;
    use VerifiesDoubles;

    public function testHookFlags(): void
    {
        $command = new DefaultSwooleFlagsCommand('test:demo');
        $this->assertSame(SWOOLE_HOOK_ALL, $command->getHookFlags());

        $command = new SwooleFlagsCommand('test:demo2');
        $this->assertSame(SWOOLE_HOOK_ALL | SWOOLE_HOOK_CURL, $command->getHookFlags());
    }

    public function testExceptionPropagatesFromExecute(): void
    {
        $output = Double::for(OutputStyle::class)->strict();
        $application = Double::for(ConsoleApplication::class)->strict();
        $application->allows('getHelperSet');

        $instance = new FooExceptionCommand('foo');
        $instance->setHypervel($this->app);
        $command = new ClassInvoker($instance);
        $command->setApplication($application);
        $command->setOutput($output);
        $input = Double::for(InputInterface::class)->strict();
        $input->allows('getOption')->returns(true);

        $this->expectException(RuntimeException::class);
        $command->execute($input, $output);
    }

    public function testExitCodeFromExitExceptionAndNormalCommand(): void
    {
        $output = Double::for(OutputStyle::class)->strict();
        $application = Double::for(ConsoleApplication::class)->strict();
        $application->allows('getHelperSet');
        $input = Double::for(InputInterface::class)->strict();
        $input->allows('getOption')->returns(true);

        /** @var FooExitCommand $command */
        $instance = new FooExitCommand;
        $instance->setHypervel($this->app);
        $command = new ClassInvoker($instance);
        $command->setApplication($application);
        $command->setOutput($output);
        $exitCode = $command->execute($input, $output);
        $this->assertSame(11, $exitCode);

        /** @var FooCommand $command */
        $instance = new FooCommand;
        $instance->setHypervel($this->app);
        $command = new ClassInvoker($instance);
        $command->setApplication($application);
        $command->setOutput($output);
        $exitCode = $command->execute($input, $output);
        $this->assertSame(0, $exitCode);
    }

    public function testSetUpTraits(): void
    {
        $output = Double::for(OutputStyle::class)->strict();
        $application = Double::for(ConsoleApplication::class)->strict();
        $application->allows('getHelperSet');
        $input = Double::for(InputInterface::class)->strict();
        $input->allows('getOption')->returns(false);

        $command = new FooTraitCommand;
        $command->setApplication($application);
        $command->setOutput($output);
        $this->assertArrayHasKey(Foo::class, (fn () => $this->setUpTraits($input, $output))->call($command));
        $this->assertSame('foo', (fn () => $this->propertyFoo)->call($command));
    }

    public function testSignalHandlersAreRemovedWhenTraitSetupFails(): void
    {
        $command = new CommandTestFailingTraitSetupCommand;
        $registry = Double::for(SignalRegistry::class)->strict();
        $registry->expects('register')->with(Argument::same($command), SIGTERM, Argument::type('callable'));
        $registry->expects('unregister')->with(Argument::same($command), null);

        $command->setHypervel($this->app);
        $command->setSignalRegistryForTest($registry);

        try {
            $command->run(new ArrayInput([]), new NullOutput);
            $this->fail('The setup exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('trait setup failed', $exception->getMessage());
        }
    }

    public function testExceptionPropagatesFromExecuteInCoroutine(): void
    {
        $this->testExceptionPropagatesFromExecute();
    }

    public function testExitCodeFromExitExceptionAndNormalCommandInCoroutine(): void
    {
        $this->testExitCodeFromExitExceptionAndNormalCommand();
    }

    public function testAfterExecuteCarriesTheFinalExitCodeAndExecutionThrowable(): void
    {
        $events = [];
        $this->app->make(Dispatcher::class)->listen(
            AfterExecute::class,
            static function (AfterExecute $event) use (&$events): void {
                $events[] = $event;
            },
        );

        $success = new class extends Command {
            public function handle(): int
            {
                return self::SUCCESS;
            }
        };
        $nonZero = new class extends Command {
            public function handle(): int
            {
                return 11;
            }
        };
        $manualFailure = new class extends Command {
            public function handle(): never
            {
                $this->fail('command failed manually');
            }
        };
        $outOfRange = new class extends Command {
            public function handle(): int
            {
                return 300;
            }
        };
        $failure = new RuntimeException('command failed');
        $throwing = new class($failure) extends Command {
            public function __construct(private readonly RuntimeException $failure)
            {
                parent::__construct();
            }

            public function handle(): never
            {
                throw $this->failure;
            }
        };

        foreach ([$success, $nonZero, $manualFailure, $outOfRange, $throwing] as $command) {
            $command->setHypervel($this->app);
        }

        $successInput = new ArrayInput([]);
        $nonZeroInput = new ArrayInput([]);
        $manualFailureInput = new ArrayInput([]);
        $outOfRangeInput = new ArrayInput([]);
        $throwingInput = new ArrayInput([]);

        $this->assertSame(Command::SUCCESS, $success->run($successInput, new NullOutput));
        $this->assertSame(11, $nonZero->run($nonZeroInput, new NullOutput));
        $this->assertSame(Command::FAILURE, $manualFailure->run($manualFailureInput, new NullOutput));
        $this->assertSame(Command::INVALID, $outOfRange->run($outOfRangeInput, new NullOutput));

        try {
            $throwing->run($throwingInput, new NullOutput);
            $this->fail('Expected the command exception to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertCount(5, $events);
        $this->assertSame(Command::SUCCESS, $events[0]->exitCode);
        $this->assertNull($events[0]->throwable);
        $this->assertSame($successInput, $events[0]->input);
        $this->assertSame(11, $events[1]->exitCode);
        $this->assertNull($events[1]->throwable);
        $this->assertSame($nonZeroInput, $events[1]->input);
        $this->assertSame(Command::FAILURE, $events[2]->exitCode);
        $this->assertNull($events[2]->throwable);
        $this->assertSame($manualFailureInput, $events[2]->input);
        $this->assertSame(Command::INVALID, $events[3]->exitCode);
        $this->assertNull($events[3]->throwable);
        $this->assertSame($outOfRangeInput, $events[3]->input);
        $this->assertSame(Command::FAILURE, $events[4]->exitCode);
        $this->assertSame($failure, $events[4]->throwable);
        $this->assertSame($throwingInput, $events[4]->input);
    }

    public function testProhibitableCommand(): void
    {
        $application = Double::for(ConsoleApplication::class)->strict();
        $application->allows('getHelperSet');

        $output = Double::for(OutputStyle::class)->strict();
        $instance = new FooProhibitableCommand;
        $instance->setHypervel($this->app);
        $command = new ClassInvoker($instance);
        $command->setApplication($application);
        $command->setOutput($output);
        $input = Double::for(InputInterface::class)->strict();
        $input->allows('getOption')->returns(true);
        $result = $command->execute($input, $output);
        $this->assertSame(FooProhibitableCommand::SUCCESS, $result);

        FooProhibitableCommand::prohibit(true);

        $output = new OutputStyle(new ArrayInput([]), new NullOutput);
        $instance = new FooProhibitableCommand;
        $instance->setHypervel($this->app);
        $instance->setApplication($application);
        $instance->setOutput($output);
        (fn () => $this->components = new Factory($output))->call($instance);
        $command = new ClassInvoker($instance);
        $input = Double::for(InputInterface::class)->strict();
        $input->allows('getOption')->returns(true);
        $result = $command->execute($input, $output);
        $this->assertSame(FooProhibitableCommand::FAILURE, $result);

        FooProhibitableCommand::prohibit(false);
    }

    public function testFailWithNullThrowsManuallyFailedExceptionWithDefaultMessage(): void
    {
        $command = new CommandTestStubCommand;

        $this->expectException(ManuallyFailedException::class);
        $this->expectExceptionMessageIs('Command failed manually.');

        $command->fail(null);
    }

    public function testFailWithStringThrowsManuallyFailedExceptionWithMessage(): void
    {
        $command = new CommandTestStubCommand;

        $this->expectException(ManuallyFailedException::class);
        $this->expectExceptionMessageIs('Custom failure message');

        $command->fail('Custom failure message');
    }

    public function testFailWithThrowableRethrowsTheSameException(): void
    {
        $command = new CommandTestStubCommand;
        $exception = new RuntimeException('Original exception');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Original exception');

        $command->fail($exception);
    }

    public function testManualFailureIsReportedOnTheErrorStreamWhenThereIsOne(): void
    {
        $command = new class extends Command {
            protected ?string $signature = 'test:manual-failure';

            public function handle(): never
            {
                $this->fail('The limit is wrong.');
            }
        };
        $command->setHypervel($this->app);

        $split = new CommandTester($command);
        $this->assertSame(Command::FAILURE, $split->execute([], ['capture_stderr_separately' => true]));
        $this->assertSame('', $split->getDisplay());
        $this->assertStringContainsString('The limit is wrong.', $split->getErrorOutput());

        $single = new CommandTester($command);
        $this->assertSame(Command::FAILURE, $single->execute([]));
        $this->assertStringContainsString('The limit is wrong.', $single->getDisplay());
    }

    public function testAFailedRunDoesNotDecideTheExitCodeOfTheNextRun(): void
    {
        $command = new class extends Command {
            protected ?string $signature = 'test:fails-once {--broken}';

            public function handle(): void
            {
                if ($this->option('broken')) {
                    $this->fail('Broken.');
                }
            }
        };
        $command->setHypervel($this->app);

        $tester = new CommandTester($command);

        $this->assertSame(Command::FAILURE, $tester->execute(['--broken' => true]));
        $this->assertSame(Command::SUCCESS, $tester->execute([]));
    }

    public function testFailWithManuallyFailedExceptionRethrowsIt(): void
    {
        $command = new CommandTestStubCommand;
        $exception = new ManuallyFailedException('Pre-created failure');

        $this->expectException(ManuallyFailedException::class);
        $this->expectExceptionMessageIs('Pre-created failure');

        $command->fail($exception);
    }

    public function testCallingClassCommandResolveCommandViaApplicationResolution(): void
    {
        $command = new class extends Command {
            /**
             * Execute the command.
             */
            public function handle(): void
            {
            }
        };

        $application = Double::for(Application::class, override: true)->strict();
        $hypervel = $application->instance();
        $command->setHypervel($hypervel);

        $input = new ArrayInput([]);
        $output = new NullOutput;
        $outputStyle = new OutputStyle($input, $output);
        $application->expects('make')->with(OutputStyle::class, ['input' => $input, 'output' => $output])->returns($outputStyle);
        $application->expects('make')->with(Factory::class, ['output' => $outputStyle])->returns(new Factory($outputStyle));
        $application->allows('bound')->returns(false);

        $application->expects('call')->with([$command, 'handle'])->resolves(function () use ($command, $application, $hypervel): void {
            $commandCalled = Double::for(Command::class)->strict();

            $application->expects('make')->with(Command::class)->returns($commandCalled);

            $commandCalled->expects('setApplication')->with(null);
            $commandCalled->expects('setHypervel')->with(Argument::same($hypervel));
            $commandCalled->expects('run');

            $command->call(Command::class);
        });
        $application->allows('runningUnitTests')->returns(true);

        $command->run($input, $output);
    }

    public function testGettingCommandArgumentsAndOptionsByClass(): void
    {
        $command = new class extends Command {
            public function handle()
            {
            }

            protected function getArguments(): array
            {
                return [
                    new InputArgument('argument-one', InputArgument::REQUIRED, 'first test argument'),
                    ['argument-two', InputArgument::OPTIONAL, 'a second test argument'],
                    [
                        'name' => 'argument-three',
                        'description' => 'a third test argument',
                        'mode' => InputArgument::OPTIONAL,
                        'default' => 'third-argument-default',
                    ],
                ];
            }

            protected function getOptions(): array
            {
                return [
                    new InputOption('option-one', 'o', InputOption::VALUE_OPTIONAL, 'first test option'),
                    ['option-two', 't', InputOption::VALUE_REQUIRED, 'second test option'],
                    [
                        'name' => 'option-three',
                        'description' => 'a third test option',
                        'mode' => InputOption::VALUE_OPTIONAL,
                        'default' => 'third-option-default',
                    ],
                ];
            }
        };

        $command->setHypervel($this->app);

        $input = new ArrayInput([
            'argument-one' => 'test-first-argument',
            'argument-two' => 'test-second-argument',
            '--option-one' => 'test-first-option',
            '--option-two' => 'test-second-option',
        ]);
        $output = new NullOutput;

        $command->run($input, $output);

        $this->assertSame('test-first-argument', $command->argument('argument-one'));
        $this->assertSame('test-second-argument', $command->argument('argument-two'));
        $this->assertSame('third-argument-default', $command->argument('argument-three'));
        $this->assertSame('test-first-option', $command->option('option-one'));
        $this->assertSame('test-second-option', $command->option('option-two'));
        $this->assertSame('third-option-default', $command->option('option-three'));
    }

    public function testNonblankReadersReturnDeclaredDefaultsAndHoldThemToTheSameRules(): void
    {
        $command = new class extends Command {
            protected ?string $signature = 'readers {target=all} {--store=main} {--tags=*alpha,beta} {--queues=*high,,low} {--check-queues}';

            public array $read = [];

            public function handle(): int
            {
                $this->read = [$this->argumentString('target'), $this->optionString('store'), $this->optionStrings('tags')];

                if ($this->option('check-queues')) {
                    $this->optionStrings('queues');
                }

                return self::SUCCESS;
            }
        };
        $command->setHypervel($this->app);

        $this->assertSame(Command::SUCCESS, $command->run(new ArrayInput([]), new NullOutput));
        $this->assertSame(['all', 'main', ['alpha', 'beta']], $command->read);

        $output = new BufferedOutput;

        $this->assertSame(Command::FAILURE, $command->run(new ArrayInput(['--check-queues' => true]), $output));
        $this->assertStringContainsString('The --queues option requires a value.', $output->fetch());
    }

    public function testGettingCommandInputAsFluentData(): void
    {
        $command = new class extends Command {
            public function handle(): void
            {
            }

            protected function getArguments(): array
            {
                return [
                    ['type', InputArgument::OPTIONAL, 'a backed enum argument'],
                    ['when', InputArgument::OPTIONAL, 'a date argument'],
                    ['role', InputArgument::OPTIONAL, 'a colliding argument'],
                ];
            }

            protected function getOptions(): array
            {
                return [
                    ['limit', null, InputOption::VALUE_OPTIONAL, 'an integer option'],
                    ['role', null, InputOption::VALUE_OPTIONAL, 'a colliding option'],
                ];
            }
        };

        $command->setHypervel($this->app);

        $command->run(new ArrayInput([
            'type' => 'foo',
            'when' => '2026-06-26',
            'role' => 'admin',
            '--limit' => '5',
            '--role' => 'user',
        ]), new NullOutput);

        $commandInput = $command->input();

        $this->assertInstanceOf(CommandInput::class, $commandInput);
        $this->assertSame(CommandInputType::Foo, $commandInput->enum('type', CommandInputType::class));
        $this->assertInstanceOf(CarbonImmutable::class, $commandInput->date('when'));
        $this->assertSame('2026-06-26', $commandInput->date('when')->format('Y-m-d'));
        $this->assertSame(5, $commandInput->integer('limit'));
        $this->assertSame('admin', $commandInput->all()['role']);
        $this->assertSame('admin', $command->input('role'));
        $this->assertSame('fallback', $command->input('missing', 'fallback'));
        $this->assertSame('admin', (string) $commandInput->string('role'));
        $this->assertSame('admin', $commandInput->arguments()['role']);
        $this->assertSame('user', $commandInput->options()['role']);
        $this->assertSame([], $commandInput->all([]));
    }

    public function testArgumentAndOptionGettersPreserveObjectValuesAndAggregateArrays(): void
    {
        $argumentDefault = new stdClass;
        $optionDefault = new stdClass;

        $command = new class($argumentDefault, $optionDefault) extends Command {
            public function __construct(
                protected object $argumentDefault,
                protected object $optionDefault,
            ) {
                parent::__construct();
            }

            public function handle(): void
            {
            }

            protected function getArguments(): array
            {
                return [new InputArgument('payload', InputArgument::OPTIONAL, default: $this->argumentDefault)];
            }

            protected function getOptions(): array
            {
                return [new InputOption('context', null, InputOption::VALUE_OPTIONAL, default: $this->optionDefault)];
            }
        };

        $command->setHypervel($this->app);
        $command->run(new ArrayInput([]), new NullOutput);

        $this->assertSame($argumentDefault, $command->argument('payload'));
        $this->assertSame($optionDefault, $command->option('context'));
        $this->assertSame($argumentDefault, $command->arguments()['payload']);
        $this->assertSame($optionDefault, $command->options()['context']);
    }

    public function testTheInputSetterOverwrite(): void
    {
        $command = new CommandTestStubCommand;
        $command->setInput(new ArrayInput([], new InputDefinition([new InputArgument('0')])));

        $this->assertFalse($command->hasArgument('foo'));
        $this->assertTrue($command->hasArgument(0));
    }

    public function testTheOutputSetterOverwrite(): void
    {
        $output = Double::for(OutputStyle::class)->strict();
        $output->expects('writeln')->with('<info>foo</info>', Argument::remaining());

        $command = new CommandTestStubCommand;
        $command->setOutput($output);

        $command->info('foo');
    }

    public function testSetHidden(): void
    {
        $command = new class extends Command {
            public function parentIsHidden(): bool
            {
                return parent::isHidden();
            }
        };

        $this->assertFalse($command->isHidden());
        $this->assertFalse($command->parentIsHidden());

        $command->setHidden(true);

        $this->assertTrue($command->isHidden());
        $this->assertTrue($command->parentIsHidden());
    }

    public function testHiddenProperty(): void
    {
        $command = new class extends Command {
            protected bool $hidden = true;

            public function parentIsHidden(): bool
            {
                return parent::isHidden();
            }
        };

        $this->assertTrue($command->isHidden());
        $this->assertTrue($command->parentIsHidden());

        $command->setHidden(false);

        $this->assertFalse($command->isHidden());
        $this->assertFalse($command->parentIsHidden());
    }

    public function testAliasesProperty(): void
    {
        $command = new class extends Command {
            protected ?string $name = 'foo:bar';

            protected array $aliases = ['bar:baz', 'baz:qux'];
        };

        $this->assertSame(['bar:baz', 'baz:qux'], $command->getAliases());
    }

    public function testChoiceIsSingleSelectByDefault(): void
    {
        $command = new CommandTestStubCommand;
        $command->setOutput($this->outputStyleWithAnswer('yes'));

        $answer = $command->choice('Do you need further help?', ['yes', 'no']);

        $this->assertSame('yes', $answer);
    }

    public function testChoiceWithMultiselect(): void
    {
        $command = new CommandTestStubCommand;
        $command->setOutput($this->outputStyleWithAnswer('option-1,option-2'));

        $answer = $command->choice('Select all that apply.', ['option-1', 'option-2', 'option-3'], null, null, true);

        $this->assertSame(['option-1', 'option-2'], $answer);
    }

    public function testChoiceReturnsNonStringListValue(): void
    {
        $command = new CommandTestStubCommand;
        $command->setOutput($this->outputStyleWithAnswer('4'));

        $answer = $command->choice('Pick a number', [1, 2, 4, 8]);

        $this->assertSame(4, $answer);
    }

    public function testChoiceReturnsNullWhenNonInteractiveWithoutDefault(): void
    {
        $input = new ArrayInput([]);
        $input->setInteractive(false);

        $command = new CommandTestStubCommand;
        $command->setOutput(new OutputStyle($input, new NullOutput));

        $this->assertNull($command->choice('Pick one', ['a', 'b']));
        $this->assertNull($command->choice('Pick many', ['a', 'b'], null, null, true));
    }

    public function testAlertBoxFitsWideCharacters(): void
    {
        $output = new BufferedOutput;

        $command = new Command;
        $command->setOutput(new OutputStyle(new ArrayInput([]), $output));

        $command->alert('ユーザーを同期');

        [$border, $message] = explode(PHP_EOL, $output->fetch());

        $this->assertSame(mb_strwidth($border), mb_strwidth($message));

        $command->alert('👍🏽');

        [$emojiBorder] = explode(PHP_EOL, $output->fetch());

        $this->assertSame(str_repeat('*', 14), $emojiBorder);
    }

    #[DataProvider('unsupportedCommandAttributes')]
    public function testUnsupportedCommandAttributesPointToTheirProperties(Closure $create, string $property): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($property);

        $create();
    }

    /**
     * Provide unsupported command attributes and their replacements.
     */
    public static function unsupportedCommandAttributes(): iterable
    {
        yield 'signature' => [fn () => new #[Signature('foo:bar')] class extends Command {}, '$signature'];
        yield 'description' => [fn () => new #[Description('Example')] class extends Command {}, '$description'];
        yield 'help' => [fn () => new #[Help('Example')] class extends Command {}, '$help'];
        yield 'hidden' => [fn () => new #[Hidden] class extends Command {}, '$hidden'];
        yield 'aliases' => [fn () => new #[Aliases(['foo:baz'])] class extends Command {}, '$aliases'];
        yield 'Symfony command' => [fn () => new #[AsCommand('foo:bar')] class extends Command {}, '$name'];
    }

    public function testUsageAttributeCanSetUsages(): void
    {
        $command = new UsageCommand;

        $this->assertSame(['foo:bar 1', 'foo:bar 1 --force'], $command->getUsages());
    }

    public function testCommandCanBeConstructedWithoutBootedApplication(): void
    {
        $command = new CommandTestStubCommand;

        $this->assertSame('test:stub', $command->getName());
    }

    public function testAccessingApplicationBeforeInjectionThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('The Hypervel application instance has not been set on this command.');

        $command = new CommandTestStubCommand;
        $command->getHypervel();
    }
}

class CommandTestStubCommand extends Command
{
    protected ?string $signature = 'test:stub';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}

#[Usage('foo:bar 1')]
#[Usage('foo:bar 1 --force')]
class UsageCommand extends Command
{
    protected ?string $signature = 'foo:bar {user}';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

trait CommandTestRegistersSignalDuringSetup
{
    protected function setUpCommandTestRegistersSignalDuringSetup(): void
    {
        $this->trap(SIGTERM, static fn (): null => null);
    }
}

trait CommandTestThrowsDuringSetup
{
    protected function setUpCommandTestThrowsDuringSetup(): void
    {
        throw new RuntimeException('trait setup failed');
    }
}

class CommandTestFailingTraitSetupCommand extends Command
{
    use CommandTestRegistersSignalDuringSetup;
    use CommandTestThrowsDuringSetup;

    protected ?string $name = 'test:trait-setup-failure';

    /**
     * Set the signal registry used during trait setup.
     */
    public function setSignalRegistryForTest(SignalRegistry $signalRegistry): void
    {
        $this->signalRegistry = $signalRegistry;
    }
}
