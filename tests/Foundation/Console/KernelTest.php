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
use Hypervel\Contracts\Http\Kernel as HttpKernelContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Events\Dispatcher;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\BootProviders;
use Hypervel\Foundation\Console\Kernel;
use Hypervel\Foundation\Events\Terminating;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function Hypervel\Coroutine\parallel;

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

    #[TestWith([false], 'before console startup')]
    #[TestWith([true], 'after console startup')]
    public function testLoadIgnoresTestFiles(bool $alreadyStarted): void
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
            if ($alreadyStarted) {
                $kernel->getArtisan();
            }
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

    public function testConsoleOpenedDuringBootReceivesConfiguredAndProviderCommands(): void
    {
        $app = Application::configure(static::applicationBasePath())
            ->withCommands([KernelTestLazyCommand::class])->create();
        $app->register(new class($app) extends ServiceProvider {
            public function boot(): void
            {
                $this->commands([KernelTestCommand::class]);
            }
        });
        $kernel = $app->make(KernelContract::class);
        $early = null;
        $hooks = [];
        ConsoleApplication::starting(static function () use (&$hooks): void {
            $hooks[] = 'initial';
            ConsoleApplication::starting(static function () use (&$hooks): void {
                $hooks[] = 'after initial';
            });
        });
        $app->booting(static function () use ($kernel, &$early): void {
            $early = $kernel->getArtisan();
        });
        $app->booted(static function () use (&$hooks): void {
            ConsoleApplication::starting(static function () use (&$hooks): void {
                $hooks[] = 'late';
                ConsoleApplication::starting(static function () use (&$hooks): void {
                    $hooks[] = 'next console';
                });
            });
        });

        $console = $kernel->getArtisan();

        $this->assertSame($early, $console);
        $this->assertSame(['initial', 'late'], $hooks);
        $this->assertTrue($console->has('kernel-test-command'));
        $this->assertTrue($console->has('kernel-test-lazy-command'));

        $kernel->setArtisan(null);
        $kernel->getArtisan();
        $this->assertSame(['initial', 'late', 'initial', 'after initial', 'late', 'next console'], $hooks);
    }

    #[TestWith([true, true], 'container reads an early console')]
    #[TestWith([true, false], 'kernel reads an early console')]
    #[TestWith([false, true], 'container builds the first console after boot')]
    public function testConsoleWaitsForHttpBoot(bool $openEarly, bool $throughContainer): void
    {
        $app = Application::configure(static::applicationBasePath())
            ->withCommands([KernelTestCommand::class])->create();
        $kernel = $app->make(KernelContract::class);
        $booting = new Channel(1);
        $requesting = new Channel(1);
        $release = new Channel(1);
        $constructedBy = null;
        ConsoleApplication::starting(static function () use (&$constructedBy): void {
            $constructedBy = Coroutine::id();
        });
        $app->booting(static function () use ($openEarly, $kernel, $booting, $release): void {
            if ($openEarly) {
                $kernel->getArtisan();
            }
            $booting->push(true);
            self::assertTrue($release->pop(2));
        });

        [$httpOwner, $consoleCaller] = parallel([
            static function () use ($app): int {
                $app->make(HttpKernelContract::class)->bootstrap();
                return Coroutine::id();
            },
            static function () use ($app, $kernel, $throughContainer, $booting, $requesting): int {
                self::assertTrue($booting->pop(2));
                $requesting->push(true);
                $console = $throughContainer ? $app->make(ConsoleApplicationContract::class) : $kernel->getArtisan();
                self::assertTrue($console->has('kernel-test-command'));
                return Coroutine::id();
            },
            static function () use ($requesting, $release): void {
                self::assertTrue($requesting->pop(2));
                usleep(1000);
                $release->push(true);
            },
        ]);

        $this->assertSame($openEarly ? $httpOwner : $consoleCaller, $constructedBy);
    }

    public function testAllDoesNotLoadCommandsDuringAFailingHttpBootstrap(): void
    {
        $app = Application::configure(static::applicationBasePath())->create();
        $kernel = new class($app, $app->make('events')) extends Kernel {
            public bool $loaded = false;

            protected function commands(): void
            {
                $this->loaded = true;
            }
        };
        $entered = new Channel(1);
        $failure = new RuntimeException('Boot failed.');
        $app->booting(static function () use ($entered, $failure): void {
            $entered->push(true);
            usleep(5000);
            throw $failure;
        });
        $expected = static fn (RuntimeException $exception) => $exception === $failure;

        parallel([
            fn () => $this->assertThrows(fn () => $app->make(HttpKernelContract::class)->bootstrap(), $expected),
            function () use ($entered, $kernel, $expected): void {
                $this->assertTrue($entered->pop(2));
                $this->assertThrows(fn () => $kernel->all(), $expected);
            },
        ]);

        $this->assertFalse($kernel->loaded);
    }

    #[TestWith([false], 'replace the kernel console')]
    #[TestWith([true], 'replace the container instance')]
    public function testStartupFailurePreservesAnExplicitConsoleReplacement(bool $throughContainer): void
    {
        $app = Application::configure(static::applicationBasePath())->create();
        $kernel = $app->make(KernelContract::class);
        $replacement = new ConsoleApplication($app, $app->make('events'), $app->version());
        $failure = new RuntimeException('Provider failed.');
        $app->booting(static fn () => $kernel->getArtisan());
        $app->booted(static function () use ($app, $kernel, $replacement, $failure, $throughContainer): void {
            if ($throughContainer) {
                $app->instance(ConsoleApplicationContract::class, $replacement);
            } else {
                $kernel->setArtisan($replacement);
            }
            throw $failure;
        });

        $this->assertThrows(fn () => $kernel->getArtisan(), static fn (RuntimeException $exception) => $exception === $failure);
        $this->assertSame($replacement, $app->make(ConsoleApplicationContract::class));
        if (! $throughContainer) {
            $this->assertSame($replacement, $kernel->getArtisan());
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
                $this->load(__DIR__ . '/Commands');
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
    }

    public function testConcurrentCommandDiscoveryRunsOnceAndLeavesTheBootedHttpKernelAvailable(): void
    {
        $kernel = new class($this->app, $this->app->make('events')) extends Kernel {
            public int $loads = 0;

            public Channel $loading;

            public Channel $release;

            protected function commands(): void
            {
                if (++$this->loads === 1) {
                    $this->loading->push(true);
                    KernelTest::assertTrue($this->release->pop(2));
                    $this->registerCommand(new KernelTestCommand);
                }
            }
        };
        $kernel->loading = new Channel(1);
        $kernel->release = new Channel(1);
        $http = $this->app->make(HttpKernelContract::class);

        parallel([
            $kernel->bootstrap(...),
            $kernel->bootstrap(...),
            static function () use ($kernel, $http): void {
                self::assertTrue($kernel->loading->pop(2));
                $http->bootstrap();
                $kernel->release->push(true);
            },
        ]);

        $this->assertSame(1, $kernel->loads);
        $this->assertInstanceOf(KernelTestCommand::class, $kernel->findCommand('kernel-test-command'));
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

    #[TestWith([false], 'two direct callers')]
    #[TestWith([true], 'direct caller during contract resolution with a rebinding listener')]
    public function testConcurrentFirstCallsShareOneReadyArtisan(bool $throughContainer): void
    {
        $kernel = $this->app->make(KernelContract::class);
        $entered = new Channel(1);
        $waiterEntered = new Channel(1);
        $release = new Channel(1);
        $starts = 0;

        $pause = static function () use ($entered, $release) {
            $entered->push(true);
            self::assertTrue($release->pop(2));
        };

        if ($throughContainer) {
            $this->app->rebinding(ConsoleApplicationContract::class, static function () {});
            $kernel->setArtisan(null);
            $this->app->beforeResolving(KernelContract::class, $pause);
        }
        ConsoleApplication::starting(static function () use (&$starts, $throughContainer, $pause) {
            if (++$starts === 1 && ! $throughContainer) {
                $pause();
            }
        });

        [$owner, $waiter] = parallel([
            fn () => $throughContainer ? $this->app->make(ConsoleApplicationContract::class) : $kernel->getArtisan(),
            static function () use ($kernel, $entered, $waiterEntered) {
                self::assertTrue($entered->pop(2));
                $waiterEntered->push(true);
                return $kernel->getArtisan();
            },
            static function () use ($waiterEntered, $release) {
                self::assertTrue($waiterEntered->pop(2));
                $release->push(true);
            },
        ]);

        $this->assertSame(1, $starts);
        $this->assertSame($owner, $waiter);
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

    /**
     * Create a console kernel.
     */
    protected function makeKernel(): Kernel
    {
        return new Kernel($this->app, $this->app->make('events'));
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

#[AsCommand(name: 'kernel-test-lazy-command')]
class KernelTestLazyCommand extends Command
{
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
