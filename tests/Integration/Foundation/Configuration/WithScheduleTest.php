<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Configuration;

use Closure;
use Hypervel\Console\Application as Artisan;
use Hypervel\Console\Commands\ScheduleListCommand;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Configuration\ApplicationBuilder;
use Hypervel\Foundation\Providers\FoundationServiceProvider;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Facade;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use ReflectionProperty;
use RuntimeException;

use function array_any;
use function array_filter;
use function array_map;
use function count;
use function range;
use function str_contains;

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

    public function testScheduleConfigurationSeesTasksFromProviders(): void
    {
        $app = Application::configure(static::applicationBasePath())
            ->withSchedule(static function (Schedule $schedule): void {
                foreach ($schedule->events() as $event) {
                    $event->description('Configured by application');
                }
            })->create();
        $app->booting(static function (Application $app): void {
            $app->make('config')->set('queue.batching.pruning.enabled', true);
        });

        $app->make(ConsoleKernel::class)->getArtisan();
        $this->assertFalse($app->resolved(Schedule::class));

        $configured = array_filter($app->make(Schedule::class)->events(), static fn ($event) => $event->description === 'Configured by application');
        $commands = array_map(static fn ($event) => $event->command, $configured);
        $this->assertTrue(array_any($commands, static fn ($command) => str_contains($command, 'queue:prune-batches')));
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
