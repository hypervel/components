<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Carbon\CarbonInterval;
use Closure;
use DateTimeInterface;
use Exception;
use Hypervel\Console\Application as ConsoleApplication;
use Hypervel\Console\Events\CommandFinished;
use Hypervel\Console\Events\CommandStarting;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Container\Container;
use Hypervel\Container\SharedResolution;
use Hypervel\Contracts\Console\Application as ApplicationContract;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application as ContainerContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Application;
use Hypervel\Foundation\Bootstrap\BootProviders;
use Hypervel\Foundation\Bus\PendingDispatch;
use Hypervel\Foundation\Events\Terminating;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Str;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Finder\Finder;
use Throwable;
use WeakMap;

use function Hypervel\Support\throw_with_previous;

class Kernel implements KernelContract
{
    use InteractsWithTime;

    /**
     * The Symfony event dispatcher implementation.
     */
    protected ?EventDispatcher $symfonyDispatcher = null;

    protected ?ApplicationContract $artisan = null;

    private ?SharedResolution $artisanResolution = null;

    private ?ConsoleApplication $provisionalArtisan = null;

    /**
     * The Artisan commands provided by the application.
     */
    protected array $commands = [];

    /**
     * The paths where Artisan commands should be automatically discovered.
     */
    protected array $commandPaths = [];

    /**
     * The paths where Artisan "routes" should be automatically discovered.
     */
    protected array $commandRoutePaths = [];

    /**
     * Indicates if the Closure commands have been loaded.
     */
    protected bool $commandsLoaded = false;

    private bool $loadingCommands = false;

    /**
     * The commands paths that have been "loaded".
     */
    protected array $loadedPaths = [];

    /**
     * The commands registered through the "load" and "command" methods.
     *
     * @var array<int, class-string<SymfonyCommand>|SymfonyCommand>
     */
    protected array $kernelCommands = [];

    /**
     * All of the registered command duration handlers.
     */
    protected array $commandLifecycleDurationHandlers = [];

    /**
     * When the currently handled command started.
     */
    protected ?CarbonImmutable $commandStartedAt = null;

    /**
     * The console application bootstrappers.
     */
    protected array $bootstrappers = [
        \Hypervel\Foundation\Bootstrap\LoadEnvironmentVariables::class,
        \Hypervel\Foundation\Bootstrap\ConfigureTerminalDimensions::class,
        \Hypervel\Foundation\Bootstrap\LoadConfiguration::class,
        \Hypervel\Foundation\Bootstrap\HandleExceptions::class,
        \Hypervel\Foundation\Bootstrap\RegisterFacades::class,
        \Hypervel\Foundation\Bootstrap\RegisterProviders::class,
        \Hypervel\Di\Bootstrap\GenerateProxies::class,
        \Hypervel\Foundation\Bootstrap\BootProviders::class,
    ];

    public function __construct(
        protected ContainerContract $app,
        protected Dispatcher $events
    ) {
        if (! defined('ARTISAN_BINARY')) {
            define('ARTISAN_BINARY', 'artisan');
        }

        $this->app->booted(function () {
            if (! $this->app->runningUnitTests()) {
                $this->rerouteSymfonyCommandEvents();
            }
        });
    }

    /**
     * Re-route the Symfony command events to their Hypervel counterparts.
     *
     * @internal
     * @return $this
     */
    public function rerouteSymfonyCommandEvents(): static
    {
        if (is_null($this->symfonyDispatcher)) {
            $this->symfonyDispatcher = new EventDispatcher;

            $this->symfonyDispatcher->addListener(ConsoleEvents::COMMAND, function (ConsoleCommandEvent $event) {
                if (! $this->events->hasListeners(CommandStarting::class)) {
                    return;
                }

                $this->events->dispatch(
                    new CommandStarting($event->getCommand()?->getName() ?? '', $event->getInput(), $event->getOutput())
                );
            });

            $this->symfonyDispatcher->addListener(ConsoleEvents::TERMINATE, function (ConsoleTerminateEvent $event) {
                if (! $this->events->hasListeners(CommandFinished::class)) {
                    return;
                }

                $this->events->dispatch(
                    new CommandFinished($event->getCommand()?->getName() ?? '', $event->getInput(), $event->getOutput(), $event->getExitCode())
                );
            });
        }

        // If the Artisan application was already created (e.g. during test
        // bootstrap), wire the dispatcher to it now so events still fire.
        if (isset($this->artisan) && $this->artisan instanceof SymfonyApplication) {
            $this->artisan->setDispatcher($this->symfonyDispatcher);
            $this->artisan->setSignalsToDispatchEvent();
        }

        return $this;
    }

    /**
     * Run the console application.
     */
    public function handle(InputInterface $input, ?OutputInterface $output = null): int
    {
        $this->commandStartedAt = CarbonImmutable::now();
        $output ??= new ConsoleOutput;

        try {
            if (in_array($input->getFirstArgument(), ['env:encrypt', 'env:decrypt'], true)) {
                $this->bootstrapWithoutBootingProviders();
            }

            $this->bootstrap();

            return $this->getArtisan()->run($input, $output);
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            try {
                $this->reportException($e);

                $this->renderException($output, $e);
            } catch (Throwable $failure) {
                throw_with_previous($failure, $e);
            }

            return 1;
        }
    }

    /**
     * Terminate the application.
     */
    public function terminate(InputInterface $input, int $status): void
    {
        $exception = null;
        $cancellation = null;

        try {
            if ($this->events->hasListeners(Terminating::class)) {
                $this->events->dispatch(new Terminating);
            }
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                $cancellation = $throwable;
            } else {
                $exception = $throwable;
            }
        }

        if ($cancellation === null) {
            try {
                $this->app->terminate();
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $cancellation = $throwable;
                } else {
                    $exception ??= $throwable;
                }
            }
        }

        if ($cancellation === null && $this->commandStartedAt !== null) {
            try {
                // Resolving config runs application callbacks, whose cleanup can wrap cancellation.
                $this->commandStartedAt = $this->commandStartedAt->setTimezone(
                    $this->app->make('config')->string('app.timezone')
                );
            } catch (Throwable $throwable) {
                if (Coroutine::causedByCancellation($throwable)) {
                    $cancellation = $throwable;
                } else {
                    $exception ??= $throwable;
                }
            }

            if ($cancellation === null) {
                foreach ($this->commandLifecycleDurationHandlers as ['threshold' => $threshold, 'handler' => $handler]) {
                    try {
                        $end ??= CarbonImmutable::now();

                        if ($this->commandStartedAt->diffInMilliseconds($end) > $threshold) {
                            $handler($this->commandStartedAt, $input, $status);
                        }
                    } catch (Throwable $throwable) {
                        if (Coroutine::causedByCancellation($throwable)) {
                            $cancellation = $throwable;

                            break;
                        }

                        $exception ??= $throwable;
                    }
                }
            }
        }

        $this->commandStartedAt = null;

        if ($cancellation !== null) {
            throw $cancellation;
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Register a callback to be invoked when the command lifecycle duration exceeds a given amount of time.
     */
    public function whenCommandLifecycleIsLongerThan(CarbonInterval|DateTimeInterface|float|int $threshold, callable $handler): void
    {
        $threshold = $threshold instanceof DateTimeInterface
            ? $this->secondsUntil($threshold) * 1000
            : $threshold;

        $threshold = $threshold instanceof CarbonInterval
            ? $threshold->totalMilliseconds
            : $threshold;

        $this->commandLifecycleDurationHandlers[] = [
            'threshold' => $threshold,
            'handler' => $handler,
        ];
    }

    /**
     * When the command being handled started.
     */
    public function commandStartedAt(): ?CarbonImmutable
    {
        return $this->commandStartedAt;
    }

    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
    }

    /**
     * Resolve a console schedule instance.
     */
    public function resolveConsoleSchedule(): Schedule
    {
        return tap(new Schedule($this->scheduleTimezone()), function ($schedule) {
            $this->schedule($schedule->useCache($this->scheduleCache()));
        });
    }

    /**
     * Get the timezone that should be used by default for scheduled events.
     */
    protected function scheduleTimezone(): ?string
    {
        $config = $this->app->make('config');

        return $config->nullableString('app.schedule_timezone', $config->string('app.timezone'));
    }

    /**
     * Get the name of the cache store that should manage scheduling mutexes.
     */
    protected function scheduleCache(): ?string
    {
        return $this->app->make('config')->nullableString('cache.schedule_store');
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
    }

    /**
     * Register a Closure based command with the application.
     *
     * Commands remain registered for the kernel's lifetime.
     *
     * @param-closure-this ClosureCommand $callback
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function command(string $signature, Closure $callback): ClosureCommand
    {
        $command = new ClosureCommand($signature, $callback);
        $this->kernelCommands[] = $command;

        // Late registrations must also reach an already-created console application.
        if (isset($this->artisan)) {
            $this->artisan->add($command);
        }

        return $command;
    }

    /**
     * Register all of the commands in the given directory.
     */
    protected function load(array|string $paths): void
    {
        $paths = array_unique(Arr::wrap($paths));

        $paths = array_filter($paths, function ($path) {
            return is_dir($path);
        });

        if (empty($paths)) {
            return;
        }

        $this->loadedPaths = array_values(
            array_unique(array_merge($this->loadedPaths, $paths))
        );

        $namespace = $this->app->getNamespace();

        $possibleCommands = new WeakMap;

        $filterCommands = function (SplFileInfo $file) use ($namespace, $possibleCommands) {
            $commandClassName = $this->commandClassFromFile($file, $namespace);

            $possibleCommands[$file] = $commandClassName;

            $command = rescue(fn () => new ReflectionClass($commandClassName), null, false);

            return $command instanceof ReflectionClass
                && $command->isSubclassOf(SymfonyCommand::class)
                && ! $command->isAbstract();
        };

        foreach ($this->findCommands($paths)->filter($filterCommands) as $file) {
            $command = $possibleCommands[$file];
            $this->kernelCommands[] = $command;
            $this->artisan?->resolve($command);
        }
    }

    /**
     * Get the Finder instance for discovering command files.
     */
    protected function findCommands(array $paths): Finder
    {
        return Finder::create()->in($paths)->name('*.php')->files();
    }

    /**
     * Extract the command class name from the given file path.
     */
    protected function commandClassFromFile(SplFileInfo $file, string $namespace): string
    {
        return $namespace . str_replace(
            ['/', '.php'],
            ['\\', ''],
            Str::after($file->getRealPath(), realpath($this->app->path()) . DIRECTORY_SEPARATOR)
        );
    }

    /**
     * Register the given command with the console application.
     */
    public function registerCommand(SymfonyCommand $command): void
    {
        $this->getArtisan()->add($command);
    }

    /**
     * Run an Artisan console command by name.
     *
     * @throws CommandNotFoundException
     * @throws Throwable when application bootstrap or command execution fails
     */
    public function call(string $command, array $parameters = [], ?OutputInterface $outputBuffer = null): int
    {
        if (in_array($command, ['env:encrypt', 'env:decrypt'], true)) {
            $this->bootstrapWithoutBootingProviders();
        }

        $this->bootstrap();

        return $this->getArtisan()->call($command, $parameters, $outputBuffer);
    }

    /**
     * Queue the given console command.
     */
    public function queue(string $command, array $parameters = []): PendingDispatch
    {
        return QueuedCommand::dispatch(func_get_args());
    }

    /**
     * Get the registered command instance with the given name, if any.
     */
    public function findCommand(string $name): ?SymfonyCommand
    {
        $artisan = $this->getArtisan();

        return $artisan->has($name) ? $artisan->get($name) : null;
    }

    /**
     * Get all of the commands registered with the console.
     */
    public function all(): array
    {
        $this->bootstrap();

        return $this->getArtisan()->all();
    }

    /**
     * Get the output for the last run command.
     */
    public function output(): string
    {
        $this->bootstrap();

        return $this->getArtisan()->output();
    }

    /**
     * Bootstrap the application for artisan commands.
     */
    public function bootstrap(): void
    {
        if ($this->app instanceof Container) {
            if ($this->commandsLoaded && $this->app->hasBeenBootstrapped()) {
                $this->app->awaitIfResolving(ApplicationContract::class);
                return;
            }

            if ($this->app instanceof Application) {
                $this->app->duringBootstrap($this->bootstrapApplicationAndCommands(...));
            } else {
                $this->app->withResolutionBarrier(ApplicationContract::class, $this->bootstrapApplicationAndCommands(...));
            }
            return;
        }

        $this->bootstrapApplicationAndCommands();
    }

    /**
     * Bootstrap the application and load its console commands once.
     */
    private function bootstrapApplicationAndCommands(): void
    {
        if (! $this->app->hasBeenBootstrapped()) {
            $this->app->bootstrapWith($this->bootstrappers());
        }

        if ($this->commandsLoaded || $this->loadingCommands) {
            return;
        }

        $this->loadingCommands = true;
        try {
            $this->commands();

            if ($this->shouldDiscoverCommands()) {
                $this->discoverCommands();
            }

            $this->commandsLoaded = true;
        } finally {
            $this->loadingCommands = false;
        }
    }

    /**
     * Discover the commands that should be automatically loaded.
     */
    protected function discoverCommands(): void
    {
        foreach ($this->commandPaths as $path) {
            $this->load($path);
        }

        $this->loadCommandRoutes($this->commandRoutePaths);
    }

    /**
     * Load the given console route files.
     */
    private function loadCommandRoutes(array $paths): void
    {
        foreach ($paths as $path) {
            if (file_exists($path)) {
                require $path;
            }
        }
    }

    /**
     * Bootstrap the application without booting service providers.
     */
    public function bootstrapWithoutBootingProviders(): void
    {
        $this->app->bootstrapWith(
            (new Collection($this->bootstrappers()))
                ->reject(fn (string $bootstrapper) => $bootstrapper === BootProviders::class)
                ->all()
        );
    }

    /**
     * Determine if the kernel should discover commands.
     */
    protected function shouldDiscoverCommands(): bool
    {
        return get_class($this) === __CLASS__;
    }

    /**
     * Get the Artisan application instance.
     */
    public function getArtisan(): ApplicationContract
    {
        if ($this->app instanceof Container) {
            $this->app->awaitIfResolving(ApplicationContract::class);
        }

        if ($this->artisanResolution !== null) {
            if ($this->artisanResolution->ownerId !== Coroutine::id()) {
                return $this->artisanResolution->await(ApplicationContract::class);
            }

            return $this->artisan ?? $this->resolveArtisan();
        }

        if ($this->artisan !== null) {
            return $this->artisan;
        }

        $resolution = new SharedResolution(Coroutine::id());
        $build = function () use ($resolution): ApplicationContract {
            $this->artisanResolution = $resolution;
            try {
                return $this->artisan ?? $this->resolveArtisan();
            } finally {
                if ($this->artisanResolution === $resolution) {
                    $this->artisanResolution = null;
                    $this->provisionalArtisan = null;
                }
            }
        };

        try {
            $artisan = $this->app instanceof Container
                ? $this->app->withSharedResolution(ApplicationContract::class, $resolution, $build)
                : $build();
        } catch (Throwable $exception) {
            $resolution->fail($exception);
            throw $exception;
        }

        $resolution->complete($artisan);
        return $artisan;
    }

    /**
     * Bootstrap the kernel and publish the console application.
     */
    private function resolveArtisan(): ApplicationContract
    {
        try {
            $this->bootstrap();

            // A provider can open Artisan while the kernel is bootstrapping.
            if ($this->artisan !== null) {
                return $this->artisan;
            }

            if ($this->app instanceof Application) {
                $this->app->deferDuringBoot($this, function (): void {
                    if ($this->artisan instanceof ConsoleApplication) {
                        $this->artisan->runPendingBootstrappers();
                    }
                });
            }

            $artisan = (new ConsoleApplication($this->app, $this->events, $this->app->version()))
                ->resolveCommands([...$this->kernelCommands, ...$this->commands])
                ->setContainerCommandLoader();

            if ($this->symfonyDispatcher instanceof EventDispatcher) {
                $artisan->setDispatcher($this->symfonyDispatcher);
            }

            if ($this->app instanceof Application) {
                $this->app->onBootFailure(fn () => $this->discardProvisionalArtisan($artisan));
            }
            $this->provisionalArtisan = $artisan;
            $this->setArtisan($artisan);
            return $artisan;
        } catch (Throwable $exception) {
            // A re-entrant startup may already have published a console on this kernel.
            if ($this->provisionalArtisan !== null) {
                $this->discardProvisionalArtisan($this->provisionalArtisan);
            }
            throw $exception;
        }
    }

    /**
     * Roll back the console created during a failed startup.
     */
    private function discardProvisionalArtisan(ConsoleApplication $artisan): void
    {
        if ($this->artisan === $artisan) {
            if ($this->app instanceof Container) {
                $this->artisan = null;
                $this->app->discardProvisionalInstance(ApplicationContract::class, $artisan);
            } else {
                $this->setArtisan(null);
            }
        }
    }

    /**
     * Set the Artisan application instance.
     */
    public function setArtisan(?ApplicationContract $artisan): void
    {
        $this->artisan = $artisan;

        if ($artisan === null) {
            $this->app->forgetInstance(ApplicationContract::class);

            return;
        }

        $this->app->instance(ApplicationContract::class, $artisan);
    }

    /**
     * Set the Artisan commands provided by the application.
     *
     * @return $this
     */
    public function addCommands(array $commands): static
    {
        $added = array_values(array_diff(array_unique($commands), $this->commands));
        if ($added !== []) {
            array_push($this->commands, ...$added);
            $this->artisan?->resolveCommands($added);
        }

        return $this;
    }

    /**
     * Set the paths that should have their Artisan commands automatically discovered.
     *
     * @return $this
     */
    public function addCommandPaths(array $paths): static
    {
        $added = array_values(array_diff(array_unique($paths), $this->commandPaths));
        array_push($this->commandPaths, ...$added);
        if ($added !== [] && $this->commandsLoaded && $this->shouldDiscoverCommands()) {
            foreach ($added as $path) {
                $this->load($path);
            }
        }

        return $this;
    }

    /**
     * Set the paths that should have their Artisan "routes" automatically discovered.
     *
     * @return $this
     */
    public function addCommandRoutePaths(array $paths): static
    {
        $added = array_values(array_diff(array_unique($paths), $this->commandRoutePaths));
        array_push($this->commandRoutePaths, ...$added);
        if ($added !== [] && $this->commandsLoaded && $this->shouldDiscoverCommands()) {
            $this->loadCommandRoutes($added);
        }

        return $this;
    }

    /**
     * Get the bootstrap classes for the application.
     */
    protected function bootstrappers(): array
    {
        return $this->bootstrappers;
    }

    /**
     * Report the exception to the exception handler.
     *
     * @param array<array-key, mixed> $context
     */
    protected function reportException(Throwable $e, array $context = []): void
    {
        $this->app->make(ExceptionHandler::class)->report($e, $context);
    }

    /**
     * Render the given exception.
     */
    protected function renderException(OutputInterface $output, Throwable $e): void
    {
        if ($output instanceof ConsoleOutputInterface) {
            $output = $output->getErrorOutput();
        }

        $this->app->make(ExceptionHandler::class)->renderForConsole($output, $e);
    }

    /**
     * Runs the current application.
     *
     * @return int 0 if everything went fine, or an error code
     *
     * @throws Exception When running fails. Bypass this when {@link setCatchExceptions()}.
     */
    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        return $this->getArtisan()->run($input, $output);
    }
}
