<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Configuration;

use Closure;
use Hypervel\Console\Application as Artisan;
use Hypervel\Console\Commands\ScheduleListCommand;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Application as ConsoleApplication;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Contracts\Http\Kernel as HttpKernel;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Configuration\ApplicationBuilder;
use Hypervel\Foundation\Providers\FoundationServiceProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\Channel;

use function Hypervel\Coroutine\parallel;

class WithScheduleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2023-01-01');
        ScheduleListCommand::resolveTerminalWidthUsing(fn () => 80);
    }

    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set([
            'auth.passwords.users.pruning.enabled' => false,
            'cache.pruning.database.enabled' => false,
            'rate-limiter.pruning.enabled' => false,
            'session.garbage_collection.enabled' => false,
            'queue.batching.pruning.enabled' => false,
        ]);
    }

    protected function resolveApplication(): ApplicationContract
    {
        return Application::configure(static::applicationBasePath())
            ->withSchedule(function ($schedule) {
                $schedule->command('schedule:clear-cache')->everyMinute();
            })
            ->withCommands([__DIR__ . '/Fixtures/console.php'])
            ->create();
    }

    public function testDisplaySchedule(): void
    {
        $this->artisan(ScheduleListCommand::class)
            ->assertSuccessful()
            ->expectsOutputToContain('  0 * * * *  php artisan test:inspire .............. Next Due: 1 hour from now')
            ->expectsOutputToContain('  * * * * *  php artisan schedule:clear-cache .... Next Due: 1 minute from now');
    }

    public function testScheduleCallbackRunsAfterConsoleRoutesAreLoaded(): void
    {
        $this->app->make(ConsoleKernel::class)->all();

        $commands = array_map(
            fn ($event) => Str::afterLast($event->command, ' '),
            $this->app->make(Schedule::class)->events()
        );

        $this->assertSame(['test:inspire', 'schedule:clear-cache'], $commands);
    }

    #[TestWith([false], 'lazy schedule after provider boot')]
    #[TestWith([true], 'Artisan opens before console routes in a booted callback')]
    public function testScheduleConfigurationSeesTasksFromProvidersAndConsoleRoutes(bool $early): void
    {
        $builder = Application::configure(static::applicationBasePath())
            ->withSchedule(static function (Schedule $schedule): void {
                foreach ($schedule->events() as $event) {
                    $event->description('Configured by application');
                }
            });
        if ($early) {
            $builder->withCommands([__DIR__ . '/Fixtures/console.php']);
        }
        $app = $builder->create();
        $app->booting(static function (Application $app): void {
            $app->make('config')->set('queue.batching.pruning.enabled', true);
        });
        if ($early) {
            $app->booted(static fn (Application $app) => $app->make(ConsoleKernel::class)->getArtisan());
        }

        $app->make(ConsoleKernel::class)->getArtisan();
        $this->assertSame($early, $app->resolved(Schedule::class));

        $configured = array_filter($app->make(Schedule::class)->events(), static fn ($event) => $event->description === 'Configured by application');
        $commands = array_map(static fn ($event) => $event->command, $configured);
        $this->assertTrue(array_any($commands, static fn ($command) => str_contains($command, 'queue:prune-batches')));
        if ($early) {
            $this->assertTrue(array_any($commands, static fn ($command) => str_contains($command, 'test:inspire')));
        }
    }

    public function testReplacingAnAlreadyResolvedScheduleAppliesTheCallback(): void
    {
        $this->app->make(Schedule::class);
        $this->app->make(ConsoleKernel::class)->all();

        (new FoundationServiceProvider($this->app))->registerConsoleSchedule();

        $commands = array_map(fn ($event) => Str::afterLast($event->command, ' '), $this->app->make(Schedule::class)->events());
        $this->assertContains('schedule:clear-cache', $commands);
    }

    public function testArtisanCannotRestartWithAPartiallyConfiguredSchedule(): void
    {
        $failure = new RuntimeException('Schedule configuration failed.');
        (new ApplicationBuilder($this->app))->withSchedule(static function (Schedule $schedule) use ($failure) {
            $schedule->command('about');
            throw $failure;
        });
        $schedule = $this->app->make(Schedule::class);
        $events = $this->app->make('events');

        $start = fn () => new Artisan($this->app, $events, $this->app->version());
        $this->assertThrows($start, static fn (RuntimeException $exception) => $exception === $failure);

        $registered = count($schedule->events());
        $this->assertThrows($start, RuntimeException::class, 'A previous callback failed');
        $this->assertCount($registered, $schedule->events());
    }

    public function testFailedScheduleDuringHttpBootDiscardsTheEarlyConsole(): void
    {
        $failure = new RuntimeException('Schedule configuration failed.');
        $app = Application::configure(static::applicationBasePath())
            ->withSchedule(static function (Schedule $schedule) use ($failure): void {
                $schedule->command('about');
                throw $failure;
            })->create();
        $app->booting(static fn (Application $app) => $app->make(ConsoleKernel::class)->getArtisan());
        $app->booted(static fn (Application $app) => $app->make(Schedule::class));

        $this->assertThrows(fn () => $app->make(HttpKernel::class)->bootstrap(), static fn (RuntimeException $exception) => $exception === $failure);
        $this->assertThrows(fn () => $app->make(ConsoleKernel::class)->getArtisan(), RuntimeException::class, 'A previous callback failed');
        $this->assertThrows(fn () => $app->make(ConsoleApplication::class), RuntimeException::class, 'A previous callback failed');
    }

    #[TestWith([false], 'kernel and console contract')]
    #[TestWith([true], 'separate Artisan instances sharing one schedule')]
    public function testConcurrentArtisanStartupCannotPublishAFailedSchedule(bool $direct): void
    {
        $kernel = $this->app->make(ConsoleKernel::class);
        $this->app->make(Schedule::class);
        $entered = new Channel(1);
        $waiterEntered = new Channel(1);
        $release = new Channel(1);
        $failure = new RuntimeException('Schedule configuration failed.');
        (new ApplicationBuilder($this->app))->withSchedule(static function (Schedule $schedule) use ($direct, $kernel, $entered, $release, $failure) {
            $schedule->command('about');
            if (! $direct) {
                $kernel->getArtisan();
            }
            $entered->push(true);
            self::assertTrue($release->pop(2));
            throw $failure;
        });

        $start = function (bool $throughContainer) use ($direct, $kernel): ?RuntimeException {
            try {
                if ($direct) {
                    new Artisan($this->app, $this->app->make('events'), $this->app->version());
                } elseif ($throughContainer) {
                    $this->app->make(ConsoleApplication::class);
                } else {
                    $kernel->getArtisan();
                }

                return null;
            } catch (RuntimeException $exception) {
                return $exception;
            }
        };

        [$owner, $waiter] = parallel([
            fn () => $start(false),
            static function () use ($entered, $waiterEntered, $start) {
                self::assertTrue($entered->pop(2));
                $waiterEntered->push(true);
                return $start(true);
            },
            static function () use ($waiterEntered, $release) {
                self::assertTrue($waiterEntered->pop(2));
                $release->push(true);
            },
        ]);

        $this->assertSame($failure, $owner);
        $this->assertSame($failure, $waiter);
        $this->assertThrows(fn () => $kernel->getArtisan(), RuntimeException::class);
    }

    public function testScheduleIsRegisteredOnceInEachClonedApplication(): void
    {
        $this->app->make(ConsoleKernel::class)->all();
        $expected = count($this->app->make(Schedule::class)->events());

        // Long-running servers such as Octane boot the application once and clone it for each request...
        $this->app->forgetInstance(ConsoleKernel::class);
        $this->app->forgetInstance(Schedule::class);

        foreach (range(1, 3) as $request) {
            $events = $this->inClonedApplication(function (Application $app): array {
                $app->make(ConsoleKernel::class)->all();

                return $app->make(Schedule::class)->events();
            });

            $this->assertCount($expected, $events, "Request #{$request} should see the schedule exactly once.");
            $this->assertSame(['test:inspire', 'schedule:clear-cache'], array_map(fn ($event) => Str::afterLast($event->command, ' '), $events));
        }
    }

    public function testResolvingTheConsoleKernelInAClonedApplicationDoesNotRetainItOnTheBaseApplication(): void
    {
        $this->app->forgetInstance(ConsoleKernel::class);

        $bootedCallbacks = new ReflectionProperty(Application::class, 'bootedCallbacks');
        $before = count($bootedCallbacks->getValue($this->app));

        foreach (range(1, 3) as $request) {
            $commands = $this->inClonedApplication(fn (Application $app): array => $app->make(ConsoleKernel::class)->all());

            $this->assertArrayHasKey('test:inspire', $commands);
        }

        $this->assertCount($before, $bootedCallbacks->getValue($this->app));
    }

    /**
     * Run the callback against a clone of the application, the way Octane handles a request.
     */
    protected function inClonedApplication(Closure $callback): mixed
    {
        $base = $this->app;

        $this->setCurrentApplication($sandbox = clone $base);

        try {
            return $callback($sandbox);
        } finally {
            $this->setCurrentApplication($base);
        }
    }

    /**
     * Make the application current for container and facade lookups.
     */
    protected function setCurrentApplication(Application $app): void
    {
        $app->instance('app', $app);
        $app->instance(Container::class, $app);

        Container::setInstance($app);

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }
}
