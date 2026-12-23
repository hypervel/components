<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Composer\Autoload\ClassLoader;
use Hypervel\Console\Application as ConsoleApplication;
use Hypervel\Console\Command;
use Hypervel\Console\Scheduling\CacheEventMutex;
use Hypervel\Console\Scheduling\CacheSchedulingMutex;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Console\Application as ConsoleApplicationContract;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\BootProviders;
use Hypervel\Foundation\Console\Kernel;
use Hypervel\Foundation\Events\Terminating;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Console\Fixtures\CachedCommands\App\Console\Commands\DiscoveredCommand;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use WeakReference;

use function realpath;
use function trim;

class KernelTest extends TestCase
{
    use VerifiesDoubles;

    protected function useTokyoApplicationTimezone(ApplicationContract $app): void
    {
        $app->make('config')->set('app.timezone', 'Asia/Tokyo');
    }

    public function testHandleCatchesExceptionsAndReturnsOne(): void
    {
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $handler->expects('report');
        $handler->expects('renderForConsole');
        $this->app->instance(ExceptionHandlerContract::class, $handler);

        $kernel = new class($this->app, $this->app->make('events')) extends Kernel {
            protected function bootstrappers(): array
            {
                return [];
            }

            public function bootstrap(): void
            {
                // Throw during bootstrap to trigger the catch block.
                throw new RuntimeException('Bootstrap failed');
            }
        };

        $result = $kernel->handle(new StringInput(''), new BufferedOutput);

        $this->assertSame(1, $result);
    }

    public function testHandleRetainsTheOriginalExceptionWhenReportingFails(): void
    {
        $original = new RuntimeException('Bootstrap failed');
        $reportingFailure = new RuntimeException('Reporting failed');

        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $handler->expects('report')->with(Argument::same($original), [])->throws($reportingFailure);
        $handler->expects('renderForConsole')->never();
        $this->app->instance(ExceptionHandlerContract::class, $handler);

        $kernel = new class($this->app, $this->app->make('events'), $original) extends Kernel {
            public function __construct(Application $app, Dispatcher $events, private readonly RuntimeException $exception)
            {
                parent::__construct($app, $events);
            }

            protected function bootstrappers(): array
            {
                return [];
            }

            public function bootstrap(): void
            {
                throw $this->exception;
            }
        };

        try {
            $kernel->handle(new StringInput(''), new BufferedOutput);
            $this->fail('Expected exception reporting to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($reportingFailure, $exception);
            $this->assertSame($original, $exception->getPrevious());
        }
    }

    public function testHandlePreservesCancellationWithoutReportingOrRenderingIt(): void
    {
        $cancellation = new CanceledException('canceled');
        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $handler->expects('report')->never();
        $handler->expects('renderForConsole')->never();
        $this->app->instance(ExceptionHandlerContract::class, $handler);

        $kernel = new class($this->app, $this->app->make('events'), $cancellation) extends Kernel {
            public function __construct(Application $app, Dispatcher $events, private readonly CanceledException $cancellation)
            {
                parent::__construct($app, $events);
            }

            protected function bootstrappers(): array
            {
                return [];
            }

            public function bootstrap(): void
            {
                throw $this->cancellation;
            }
        };

        try {
            $kernel->handle(new StringInput(''), new BufferedOutput);
            $this->fail('Expected console handling to preserve cancellation.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testBootstrapWithoutBootingProvidersSkipsBootProviders(): void
    {
        $bootstrappedWith = null;

        $kernel = $this->app->make(KernelContract::class);

        // Replace the app with a spy that captures what bootstrappers are used.
        $app = Double::for($this->app, override: true)->passthru();
        $app->expects('bootstrapWith')->with(Argument::capture($bootstrappedWith));

        // Use reflection to replace the app on the kernel.
        $reflection = new ReflectionProperty($kernel, 'app');
        $reflection->setValue($kernel, $app->instance());

        $kernel->bootstrapWithoutBootingProviders();

        $this->assertNotNull($bootstrappedWith);
        $this->assertNotContains(BootProviders::class, $bootstrappedWith);
    }

    #[DefineEnvironment('useTokyoApplicationTimezone')]
    public function testMissingScheduleTimezoneUsesTheApplicationTimezone(): void
    {
        $event = $this->app->make(KernelContract::class)
            ->resolveConsoleSchedule()
            ->call(static fn (): null => null);

        $this->assertSame('Asia/Tokyo', $event->nextRunDate()->getTimezone()->getName());
    }

    public function testNullScheduleCacheUsesTheDefaultStoreForBothMutexes(): void
    {
        $this->app->make('config')->set('cache.schedule_store', null);

        $this->app->make(KernelContract::class)->resolveConsoleSchedule();

        $this->assertNull($this->app->make(CacheEventMutex::class)->store);
        $this->assertNull($this->app->make(CacheSchedulingMutex::class)->store);
    }

    public function testConfiguredScheduleCacheUsesTheSelectedStoreForBothMutexes(): void
    {
        $this->app->make('config')->set('cache.schedule_store', 'scheduling');

        $this->app->make(KernelContract::class)->resolveConsoleSchedule();

        $this->assertSame('scheduling', $this->app->make(CacheEventMutex::class)->store);
        $this->assertSame('scheduling', $this->app->make(CacheSchedulingMutex::class)->store);
    }

    public function testLoadIgnoresTestFiles(): void
    {
        $files = new Filesystem;
        $directory = $this->app->path('Console/Commands/Discovery');
        $loader = new ClassLoader;
        $loader->addPsr4('App\Console\Commands\Discovery\\', $directory);

        try {
            $files->ensureDirectoryExists($directory);
            $files->put($directory . '/ExampleCommand.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Console\Commands\Discovery;

use Hypervel\Console\Command;

class ExampleCommand extends Command
{
    protected ?string $signature = 'example';

    public function handle(): void {}
}
PHP);
            $files->put($directory . '/ExampleCommandTest.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Console\Commands\Discovery;

use Hypervel\Console\Command;

class ExampleCommandTest extends Command
{
    protected ?string $signature = 'example-test';

    public function handle(): void {}
}
PHP);
            $files->put($directory . '/ExampleCommandUnitTest.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Console\Commands\Discovery;

use Hypervel\Tests\TestCase;

class ExampleCommandUnitTest extends TestCase
{
    public function testCommand(): void
    {
        $this->assertTrue(true);
    }
}
PHP);
            $loader->register();

            $kernel = new Kernel($this->app, $this->app->make('events'));
            $kernel->addCommandPaths([$directory]);

            $commands = collect($kernel->getArtisan()->all())
                ->map(static fn (SymfonyCommand $command): string => $command::class)->all();

            $this->assertContains('App\Console\Commands\Discovery\ExampleCommand', $commands);
            $this->assertContains('App\Console\Commands\Discovery\ExampleCommandTest', $commands);
            $this->assertNotContains('App\Console\Commands\Discovery\ExampleCommandUnitTest', $commands);
            $this->assertFalse((new Kernel($this->app, $this->app->make('events')))->getArtisan()->has('example'));
        } finally {
            $loader->unregister();
            $files->deleteDirectory($directory);
        }
    }

    public function testApplicationKernelsCanOverrideTheProtectedConsoleHooks(): void
    {
        $kernel = new class($this->app, $this->app->make('events')) extends Kernel {
            public array $calls = [];

            /**
             * Record that the schedule was defined.
             */
            protected function schedule(Schedule $schedule): void
            {
                $this->calls[] = 'schedule';
            }

            /**
             * Load commands the way a Laravel application kernel does.
             */
            protected function commands(): void
            {
                KernelTest::assertSame([], $this->calls, 'Command registration re-entered discovery.');
                $this->load(__DIR__ . '/Commands');
                $this->registerCommand(new KernelTestCommand);
            }

            /**
             * Record the loaded paths before registering their commands.
             */
            protected function load(array|string $paths): void
            {
                $this->calls[] = $paths;

                parent::load($paths);
            }
        };

        $kernel->bootstrap();
        $kernel->resolveConsoleSchedule();

        $this->assertSame([__DIR__ . '/Commands', 'schedule'], $kernel->calls);
        $this->assertInstanceOf(KernelTestCommand::class, $kernel->findCommand('kernel-test-command'));
    }

    public function testCommandsRegisteredDuringProviderBootReachTheFinalConsole(): void
    {
        $app = Application::configure(static::applicationBasePath())->create();
        $kernel = $app->make(KernelContract::class);
        $first = new SymfonyCommand('test:first');
        $second = new SymfonyCommand('test:second');
        $app->booting(static function () use ($kernel, $first, $second): void {
            $kernel->registerCommand($first);
            $console = $kernel->getArtisan();
            $kernel->registerCommand($second);
            self::assertSame($second, $console->get('test:second'));
        });

        $console = $kernel->getArtisan();
        $this->assertSame($first, $console->get('test:first'));
        $this->assertSame($second, $console->get('test:second'));
    }

    public function testSetArtisanSynchronizesTheKernelAndContainerBeforeReboundCallbacks(): void
    {
        $kernel = $this->app->make(KernelContract::class);
        $kernel->getArtisan();
        $reboundApplication = null;

        $this->app->rebinding(ConsoleApplicationContract::class, function () use ($kernel, &$reboundApplication): void {
            $reboundApplication = $kernel->getArtisan();
        });

        $replacement = new ConsoleApplication($this->app, $this->app->make('events'), $this->app->version());
        $kernel->setArtisan($replacement);

        $this->assertSame($replacement, $kernel->getArtisan());
        $this->assertSame($replacement, $this->app->make(ConsoleApplicationContract::class));
        $this->assertSame($replacement, $reboundApplication);
    }

    public function testClearingArtisanPreservesTheBindingAndLazilyBuildsAFreshApplication(): void
    {
        $kernel = $this->app->make(KernelContract::class);
        $first = $this->app->make(ConsoleApplicationContract::class);
        $resolvedFreshApplication = false;

        $this->app->resolving(ConsoleApplicationContract::class, function () use (&$resolvedFreshApplication): void {
            $resolvedFreshApplication = true;
        });

        $kernel->setArtisan(null);

        $this->assertFalse($resolvedFreshApplication);
        $this->assertTrue($this->app->resolved(ConsoleApplicationContract::class));

        $fresh = $this->app->make(ConsoleApplicationContract::class);

        $this->assertTrue($resolvedFreshApplication);
        $this->assertNotSame($first, $fresh);
        $this->assertSame($fresh, $kernel->getArtisan());
    }

    public function testClearingDirectlyConstructedArtisanLetsTheNextAccessRebuildIt(): void
    {
        $kernel = $this->app->make(KernelContract::class);
        $first = $kernel->getArtisan();
        $kernel->command('kernel-test-late-command', fn (): int => 0);
        $this->assertTrue($first->has('kernel-test-late-command'));

        $kernel->setArtisan(null);

        $this->assertFalse($this->app->resolved(ConsoleApplicationContract::class));

        $fresh = $kernel->getArtisan();

        $this->assertNotSame($first, $fresh);
        $this->assertSame($fresh, $this->app->make(ConsoleApplicationContract::class));
        $this->assertTrue($fresh->has('kernel-test-late-command'));
    }

    public function testReportExceptionDelegatesToExceptionHandler(): void
    {
        $exception = new RuntimeException('Test exception');

        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $handler->expects('report')->with(Argument::same($exception), []);
        $this->app->instance(ExceptionHandlerContract::class, $handler);

        $kernel = new Kernel($this->app, $this->app->make('events'));

        $method = new ReflectionMethod($kernel, 'reportException');
        $method->invoke($kernel, $exception);
    }

    public function testRenderExceptionDelegatesToExceptionHandler(): void
    {
        $exception = new RuntimeException('Test exception');
        $output = new BufferedOutput;

        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $handler->expects('renderForConsole')->with(Argument::same($output), Argument::same($exception));
        $this->app->instance(ExceptionHandlerContract::class, $handler);

        $kernel = new Kernel($this->app, $this->app->make('events'));

        $method = new ReflectionMethod($kernel, 'renderException');
        $method->invoke($kernel, $output, $exception);
    }

    public function testRenderThrowableUsesConsoleErrorOutput(): void
    {
        $exception = new RuntimeException('Test exception');
        $output = new ConsoleOutput;
        $errorOutput = new BufferedOutput;
        $output->setErrorOutput($errorOutput);

        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $handler->expects('renderForConsole')->with(Argument::same($errorOutput), Argument::same($exception));
        $this->app->instance(ExceptionHandlerContract::class, $handler);

        $kernel = new Kernel($this->app, $this->app->make('events'));

        $method = new ReflectionMethod($kernel, 'renderException');
        $method->invoke($kernel, $output, $exception);
    }

    public function testHandleWithNullOutputPreservesOriginalThrowable(): void
    {
        $reportedException = null;

        $handler = Double::for(ExceptionHandlerContract::class)->strict();
        $handler->expects('report')->resolves(function (RuntimeException $exception) use (&$reportedException): void {
            $reportedException = $exception;
        });
        $handler->expects('renderForConsole')->with(
            Argument::satisfies(fn (OutputInterface $output): bool => ! $output instanceof ConsoleOutputInterface),
            Argument::satisfies(function (RuntimeException $exception) use (&$reportedException): bool {
                return $exception === $reportedException && $exception->getMessage() === 'Bootstrap failed';
            }),
        );
        $this->app->instance(ExceptionHandlerContract::class, $handler);

        $kernel = new class($this->app, $this->app->make('events')) extends Kernel {
            protected function bootstrappers(): array
            {
                return [];
            }

            public function bootstrap(): void
            {
                throw new RuntimeException('Bootstrap failed');
            }
        };

        $this->assertSame(1, $kernel->handle(new StringInput('')));
    }

    public function testHandleRebindsInputAfterPreBootstrapCommandResolution(): void
    {
        $kernel = $this->app->make(KernelContract::class);
        $kernel->registerCommand(new KernelPreboundInputCommand);
        $input = new ArgvInput([
            'artisan',
            'test:prebound-input',
            '--value=configured',
        ]);
        $output = new BufferedOutput;

        $this->assertSame(
            'test:prebound-input',
            ConsoleApplication::resolveCommandName($input),
        );

        $status = $kernel->handle($input, $output);
        $kernel->terminate($input, $status);

        $this->assertSame(0, $status);
        $this->assertSame('configured', trim($output->fetch()));
    }

    public function testItDispatchesTerminatingEvent(): void
    {
        $called = [];
        $app = new Application;
        $events = new Dispatcher($app);
        $app->instance('events', $events);
        $kernel = new Kernel($app, $events);
        $events->listen(function (Terminating $terminating) use (&$called) {
            $called[] = 'terminating event';
        });
        $app->terminating(function () use (&$called) {
            $called[] = 'terminating callback';
        });

        $kernel->terminate(new StringInput('tinker'), 0);

        $this->assertSame([
            'terminating event',
            'terminating callback',
        ], $called);
    }

    public function testFindCommandReturnsNullWhenTheCommandDoesNotExist(): void
    {
        $kernel = $this->makeKernel();

        $command = $kernel->findCommand('not-a-real-command');

        $this->assertNull($command);
    }

    public function testFindCommandRetrievesTheCommand(): void
    {
        $kernel = $this->makeKernel();
        $kernel->registerCommand(new KernelTestCommand);

        $command = $kernel->findCommand('kernel-test-command');

        $this->assertInstanceOf(KernelTestCommand::class, $command);
    }

    public function testRegisterCommandAttachesImmediatelyAndReleasesReplacedCommands(): void
    {
        $kernel = $this->makeKernel();
        $command = new SymfonyCommand('test:replace');
        $original = WeakReference::create($command);

        $kernel->registerCommand($command);
        $this->assertNotNull($command->getApplication());

        unset($command);
        $kernel->registerCommand(new SymfonyCommand('test:replace'));
        $this->assertNull($original->get());
    }

    public function testFindCommandDoesNotResolveOtherLazilyRegisteredCommands(): void
    {
        KernelTestLazyCommand::$constructionAttempts = 0;
        $kernel = $this->makeKernel();
        $artisan = $kernel->getArtisan();
        $artisan->resolveCommands([KernelTestLazyCommand::class]);
        $artisan->setContainerCommandLoader();

        $kernel->registerCommand(new KernelTestCommand);

        $command = $kernel->findCommand('kernel-test-command');

        $this->assertInstanceOf(KernelTestCommand::class, $command);
        $this->assertSame(0, KernelTestLazyCommand::$constructionAttempts);

        $command = $kernel->findCommand('kernel-test-lazy-command');
        $this->assertSame(1, KernelTestLazyCommand::$constructionAttempts);
        $this->assertInstanceOf(KernelTestLazyCommand::class, $command);
    }

    public function testFindCommandReturnsTheSameInstanceOnSubsequentCalls(): void
    {
        KernelTestLazyCommand::$constructionAttempts = 0;
        $kernel = $this->makeKernel();
        $artisan = $kernel->getArtisan();
        $artisan->resolveCommands([KernelTestLazyCommand::class]);
        $artisan->setContainerCommandLoader();

        $first = $kernel->findCommand('kernel-test-lazy-command');
        $second = $kernel->findCommand('kernel-test-lazy-command');

        $this->assertSame($first, $second);
        $this->assertSame(1, KernelTestLazyCommand::$constructionAttempts);
    }

    public function testClosureCommandsAreOnlyRegisteredWithTheKernelThatDefinedThem(): void
    {
        $kernel = $this->makeKernel();
        $kernel->command('kernel-test-closure-command', fn (): int => 0);

        $this->assertTrue($kernel->getArtisan()->has('kernel-test-closure-command'));
        $this->assertFalse($this->makeKernel()->getArtisan()->has('kernel-test-closure-command'));
    }

    public function testDiscoverCommandsRemembersTheCommandsFoundInTheCommandPaths(): void
    {
        $kernel = $this->makeDiscoveringKernel();

        $this->assertNull($kernel->discoveredCommands());

        $kernel->bootstrap();

        $this->assertSame([DiscoveredCommand::class], $kernel->discoveredCommands());
        $this->assertTrue($kernel->getArtisan()->has('discovered-command'));
        $this->assertTrue($kernel->getArtisan()->has('route-closure-command'));
    }

    public function testDiscoverCommandsUsesTheGivenDiscoveredCommandsWithoutScanningTheCommandPaths(): void
    {
        $calls = 0;

        Kernel::alwaysUseDiscoveredCommands(function () use (&$calls): array {
            ++$calls;

            return [KernelTestCommand::class];
        });

        $kernel = $this->makeDiscoveringKernel();
        $artisan = $kernel->getArtisan();

        $this->assertSame(1, $calls);
        $this->assertSame([KernelTestCommand::class], $kernel->discoveredCommands());
        $this->assertTrue($artisan->has('kernel-test-command'));
        $this->assertFalse($artisan->has('discovered-command'));
        $this->assertTrue($artisan->has('route-closure-command'));
        $this->assertSame(
            [realpath(__DIR__ . '/Fixtures/CachedCommands') . '/App/Console/Commands'],
            (new ReflectionProperty($kernel, 'loadedPaths'))->getValue($kernel),
        );
    }

    public function testRouteClosureCommandsAreRegisteredOnEveryKernelWhenUsingTheDiscoveredCommands(): void
    {
        $first = $this->makeDiscoveringKernel();
        $first->bootstrap();

        Kernel::alwaysUseDiscoveredCommands(fn (): array => $first->discoveredCommands());

        $second = $this->makeDiscoveringKernel();

        $firstClosure = $first->getArtisan()->get('route-closure-command');
        $secondClosure = $second->getArtisan()->get('route-closure-command');

        $this->assertTrue($second->getArtisan()->has('discovered-command'));
        $this->assertNotSame($firstClosure, $secondClosure);
    }

    /**
     * Create a console kernel.
     */
    protected function makeKernel(): Kernel
    {
        return new Kernel($this->app, $this->app->make('events'));
    }

    /**
     * Create a console kernel that discovers the fixture commands when it is bootstrapped.
     */
    protected function makeDiscoveringKernel(): Kernel
    {
        $basePath = realpath(__DIR__ . '/Fixtures/CachedCommands');

        $app = new Application($basePath);
        $app->useAppPath($basePath . '/App');
        $app->instance(ModuleRegistry::class, new ModuleRegistry([], $app->basePath('vendor')));
        $app->bootstrapWith([]);
        $events = new Dispatcher($app);
        $app->instance('events', $events);

        return (new Kernel($app, $events))
            ->addCommandPaths([$basePath . '/App/Console/Commands'])
            ->addCommandRoutePaths([$basePath . '/routes/console.php']);
    }
}

class KernelTestCommand extends Command
{
    protected ?string $signature = 'kernel-test-command';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class KernelTestLazyCommand extends Command
{
    protected ?string $name = 'kernel-test-lazy-command';

    public static int $constructionAttempts = 0;

    /**
     * Create a new command instance.
     */
    public function __construct()
    {
        parent::__construct();

        ++static::$constructionAttempts;
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
    }
}

class KernelPreboundInputCommand extends Command
{
    protected ?string $signature = 'test:prebound-input {--value=}';

    public function handle(): void
    {
        $this->line((string) $this->option('value'));
    }
}
