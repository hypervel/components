<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console;

use Carbon\CarbonInterval;
use Closure;
use DateTimeInterface;
use Hypervel\Cache\CacheManager;
use Hypervel\Console\Application as ConsoleApplication;
use Hypervel\Console\Events\CommandFinished;
use Hypervel\Console\Events\CommandStarting;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Console\Application as ApplicationContract;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application as ContainerContract;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Bootstrap\BootProviders;
use Hypervel\Foundation\Bus\PendingDispatch;
use Hypervel\Foundation\Events\Terminating;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Modules\ModuleRegistry;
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

use function array_filter;
use function array_merge;
use function array_push;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function define;
use function defined;
use function file_exists;
use function func_get_args;
use function Hypervel\Support\throw_with_previous;
use function in_array;
use function is_dir;
use function is_null;
use function realpath;
use function str_replace;

class Kernel implements KernelContract
{
    use InteractsWithTime;

    /**
     * The Symfony event dispatcher implementation.
     */
    protected ?EventDispatcher $symfonyDispatcher = null;

    protected ?ApplicationContract $artisan = null;

    /**
     * The Artisan commands provided by the application.
     *
     * @var array<int, string>
     */
    protected array $commands = [];

    /**
     * The paths where Artisan commands should be automatically discovered.
     *
     * @var array<int, string>
     */
    protected array $commandPaths = [];

    /**
     * The paths where Artisan "routes" should be automatically discovered.
     *
     * @var array<int, string>
     */
    protected array $commandRoutePaths = [];

    /**
     * Indicates if the Closure commands have been loaded.
     */
    protected bool $commandsLoaded = false;

    private bool $bootstrapping = false;

    /**
     * Command instances registered before the final console is available.
     *
     * @var list<SymfonyCommand>
     */
    private array $pendingRegisteredCommands = [];

    /**
     * The commands paths that have been "loaded".
     *
     * @var list<string>
     */
    protected array $loadedPaths = [];

    /**
     * The commands registered through the "load" and "command" methods.
     *
     * @var array<int, class-string<SymfonyCommand>|SymfonyCommand>
     */
    protected array $kernelCommands = [];

    /**
     * The commands discovered in the command paths, if discovery has run.
     *
     * @var null|list<class-string<SymfonyCommand>>
     */
    protected ?array $discoveredCommands = null;

    /**
     * The callback that should be used to resolve the discovered commands instead of scanning the command paths.
     *
     * @var null|(Closure(): list<class-string<SymfonyCommand>>)
     */
    protected static ?Closure $alwaysUseDiscoveredCommands = null;

    /**
     * All of the registered command duration handlers.
     *
     * @var array<int, array{threshold: float|int, handler: callable}>
     */
    protected array $commandLifecycleDurationHandlers = [];

    /**
     * When the currently handled command started.
     */
    protected ?CarbonImmutable $commandStartedAt = null;

    /**
     * The console application bootstrappers.
     *
     * @var array<int, class-string>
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
                // LoadConfiguration binds env after loading the files needed by logging and command timing.
                if (! $this->app->bound('env')) {
                    $this->commandStartedAt = null;
                    (new SymfonyApplication)->renderThrowable($e, $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output);

                    return 1;
                }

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

        if ($cancellation === null && $this->commandStartedAt !== null && $this->commandLifecycleDurationHandlers !== []) {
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
     *
     * Duration handlers persist on the singleton Kernel for the worker lifetime
     * and run on every subsequent command.
     */
    #[BootOnly(whenShared: true)]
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
        $schedule = new Schedule($this->app->make(CacheManager::class), $this->scheduleTimezone());
        $this->schedule($schedule);

        return $schedule;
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
     * Register the commands for the application.
     */
    protected function commands(): void
    {
    }

    /**
     * Register a Closure based command with the application.
     *
     * Commands remain registered for the kernel's lifetime.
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
     *
     * @param array<int, string>|string $paths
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

        $modules = $this->app->make(ModuleRegistry::class);
        $namespace = null;

        $possibleCommands = new WeakMap;

        $filterCommands = function (SplFileInfo $file) use ($modules, &$namespace, $possibleCommands) {
            $commandClassName = $modules->classFromFile($file->getRealPath())
                ?? $this->commandClassFromFile($file, $namespace ??= $this->app->getNamespace());

            $possibleCommands[$file] = $commandClassName;

            // @phpstan-ignore argument.type (reflection checks the candidate name and missing classes are skipped)
            $command = rescue(fn () => new ReflectionClass($commandClassName), null, false);

            return $command instanceof ReflectionClass
                && $command->isSubclassOf(SymfonyCommand::class)
                && ! $command->isAbstract();
        };

        foreach ($this->findCommands($paths)->filter($filterCommands) as $file) {
            $this->kernelCommands[] = $possibleCommands[$file];
        }
    }

    /**
     * Get the Finder instance for discovering command files.
     *
     * @param array<int, string> $paths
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
        if ($this->bootstrapping) {
            $this->pendingRegisteredCommands[] = $command;
            $this->artisan?->add($command);
            return;
        }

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
     * Run an Artisan console command from an already-tokenized input.
     *
     * @throws CommandNotFoundException
     * @throws Throwable when application bootstrap or command execution fails
     */
    public function callInput(InputInterface $input, ?OutputInterface $outputBuffer = null): int
    {
        if (in_array($input->getFirstArgument(), ['env:encrypt', 'env:decrypt'], true)) {
            $this->bootstrapWithoutBootingProviders();
        }

        $this->bootstrap();

        return $this->getArtisan()->callInput($input, $outputBuffer);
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
        $needsBootstrap = ! $this->app->hasBeenBootstrapped();
        if (! $needsBootstrap && $this->commandsLoaded) {
            return;
        }

        $wasBootstrapping = $this->bootstrapping;
        $this->bootstrapping = true;
        try {
            if ($needsBootstrap) {
                $this->app->bootstrapWith($this->bootstrappers());
            }

            // Discovery runs once because console route files can schedule tasks. If a provider
            // opens Artisan during boot, command directories and route files registered later are missed.
            if (! $this->commandsLoaded) {
                $this->commands();

                if ($this->shouldDiscoverCommands()) {
                    $this->discoverCommands();
                }

                $this->commandsLoaded = true;
            }
        } catch (Throwable $exception) {
            if (! $wasBootstrapping) {
                $this->pendingRegisteredCommands = [];
            }
            throw $exception;
        } finally {
            $this->bootstrapping = $wasBootstrapping;
        }
    }

    /**
     * Discover the commands that should be automatically loaded.
     */
    protected function discoverCommands(): void
    {
        $moduleCommandPaths = [];
        $moduleRoutePaths = [];

        // Like the application's own paths, module paths are only read once the application has booted.
        if ($this->app->isBooted()) {
            foreach ($this->app->make(ModuleRegistry::class)->enabled() as $module) {
                $moduleCommandPaths[] = $module->sourcePath('Console/Commands');
                $moduleRoutePaths[] = $module->path('routes/console.php');
            }
        }

        // Load module commands before application commands so application overrides win.
        $commandPaths = array_unique([...$moduleCommandPaths, ...$this->commandPaths]);

        if (static::$alwaysUseDiscoveredCommands !== null) {
            $discoveredCommands = $this->discoveredCommands = $this->app->call(static::$alwaysUseDiscoveredCommands);

            $this->loadedPaths = array_values(
                array_unique(array_merge($this->loadedPaths, array_filter($commandPaths, is_dir(...))))
            );

            array_push($this->kernelCommands, ...$discoveredCommands);
        } else {
            $count = count($this->kernelCommands);

            foreach ($commandPaths as $path) {
                $this->load($path);
            }

            // @phpstan-ignore assign.propertyType (load() appends command class names)
            $this->discoveredCommands = array_slice($this->kernelCommands, $count);
        }

        foreach (array_unique([...$moduleRoutePaths, ...$this->commandRoutePaths]) as $path) {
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
        return $this::class === __CLASS__;
    }

    /**
     * Get the Artisan application instance.
     */
    public function getArtisan(): ApplicationContract
    {
        if (isset($this->artisan)) {
            if ($this->pendingRegisteredCommands !== [] && ! $this->bootstrapping) {
                $this->pendingRegisteredCommands = [];
            }
            return $this->artisan;
        }

        $this->bootstrap();

        // A provider may have opened Artisan during bootstrap. Build the final console
        // here so application commands take precedence over provider commands.
        $artisan = (new ConsoleApplication($this->app, $this->events, $this->app->version()))
            ->resolveCommands([...$this->kernelCommands, ...$this->commands, ...$this->pendingRegisteredCommands])
            ->setContainerCommandLoader();

        if ($this->symfonyDispatcher instanceof EventDispatcher) {
            $artisan->setDispatcher($this->symfonyDispatcher);
        }

        if (! $this->bootstrapping) {
            $this->pendingRegisteredCommands = [];
        }
        $this->setArtisan($artisan);

        return $artisan;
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
        $this->commands = array_values(
            array_unique(
                array_merge($this->commands, $commands)
            )
        );

        return $this;
    }

    /**
     * Set the paths that should have their Artisan commands automatically discovered.
     *
     * @return $this
     */
    public function addCommandPaths(array $paths): static
    {
        $this->commandPaths = array_values(array_unique(array_merge($this->commandPaths, $paths)));

        return $this;
    }

    /**
     * Set the paths that should have their Artisan "routes" automatically discovered.
     *
     * @return $this
     */
    public function addCommandRoutePaths(array $paths): static
    {
        $this->commandRoutePaths = array_values(array_unique(array_merge($this->commandRoutePaths, $paths)));

        return $this;
    }

    /**
     * Get the commands discovered in the command paths, or null if discovery has not run.
     *
     * @return null|list<class-string<SymfonyCommand>>
     */
    public function discoveredCommands(): ?array
    {
        return $this->discoveredCommands;
    }

    /**
     * Resolve the discovered commands using the given callback instead of scanning the command paths.
     *
     * The callback persists in a static property used while the console kernel boots;
     * runtime use has no effect on already-discovered commands.
     *
     * @param null|(Closure(): list<class-string<SymfonyCommand>>) $callback
     */
    #[BootOnly]
    public static function alwaysUseDiscoveredCommands(?Closure $callback): void
    {
        static::$alwaysUseDiscoveredCommands = $callback;
    }

    /**
     * Get the bootstrap classes for the application.
     *
     * @return array<int, class-string>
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
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$alwaysUseDiscoveredCommands = null;
    }
}
