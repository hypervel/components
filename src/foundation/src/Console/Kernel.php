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
use Hypervel\Support\ClassDiscovery;
use Hypervel\Support\InteractsWithTime;
use Hypervel\Support\Modules\ModuleRegistry;
use LogicException;
use ReflectionClass;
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

use function array_diff;
use function array_filter;
use function array_merge;
use function array_unique;
use function array_values;
use function define;
use function defined;
use function func_get_args;
use function Hypervel\Support\throw_with_previous;
use function in_array;
use function is_dir;
use function is_file;
use function is_null;
use function is_subclass_of;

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

    private bool $loadingCommands = false;

    /**
     * Command instances registered before the final console is available.
     *
     * @var list<SymfonyCommand>
     */
    private array $pendingRegisteredCommands = [];

    /**
     * The commands registered through the "load" and "command" methods.
     *
     * @var array<int, class-string<SymfonyCommand>|SymfonyCommand>
     */
    protected array $kernelCommands = [];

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
        $paths = array_filter(array_unique(Arr::wrap($paths)), is_dir(...));
        if ($paths === []) {
            return;
        }

        $discovery = $this->app->make(ClassDiscovery::class);
        foreach ($discovery->classes($this->findCommands($paths), $this->app->make(ModuleRegistry::class)) as $class) {
            if (is_subclass_of($class, SymfonyCommand::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $this->kernelCommands[] = $class;
            }
        }
    }

    /** @param array<int, string> $paths */
    protected function findCommands(array $paths): Finder
    {
        return Finder::create()->in($paths)->name('*.php')->files();
    }

    /**
     * Register the given command with the console application.
     */
    public function registerCommand(SymfonyCommand $command): void
    {
        if (! $this->app->isBooted() || $this->loadingCommands) {
            $this->pendingRegisteredCommands[] = $command;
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
        if (! $this->app->hasBeenBootstrapped()) {
            $this->app->bootstrapWith($this->bootstrappers());
        }

        // HTTP boot and environment commands can open the console before providers have booted.
        if ($this->commandsLoaded || $this->loadingCommands || ! $this->app->isBooted()) {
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
        $moduleCommandPaths = [];
        $moduleRoutePaths = [];

        foreach ($this->app->make(ModuleRegistry::class)->enabled() as $module) {
            $moduleCommandPaths[] = $module->sourcePath('Console/Commands');
            $path = $module->path('routes/console.php');
            if (is_file($path)) {
                $moduleRoutePaths[] = $path;
            }
        }

        // Load module commands before application commands so application overrides win.
        $this->load([...$moduleCommandPaths, ...$this->commandPaths]);

        foreach (array_unique([...$moduleRoutePaths, ...$this->commandRoutePaths]) as $path) {
            require $path;
        }
    }

    /**
     * Bootstrap the application without booting service providers.
     */
    public function bootstrapWithoutBootingProviders(): void
    {
        if (! $this->app->hasBeenBootstrapped()) {
            $this->app->bootstrapWith(array_diff($this->bootstrappers(), [BootProviders::class]));
        }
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
        if ($this->artisan !== null) {
            return $this->artisan;
        }

        $this->bootstrap();

        // A booted callback may already have built the final console.
        if ($this->artisan !== null) {
            return $this->artisan;
        }

        $artisan = (new ConsoleApplication($this->app, $this->events, $this->app->version()))
            ->resolveCommands([...$this->kernelCommands, ...($this->commandsLoaded ? $this->commands : []), ...$this->pendingRegisteredCommands])
            ->setContainerCommandLoader();

        if ($this->symfonyDispatcher instanceof EventDispatcher) {
            $artisan->setDispatcher($this->symfonyDispatcher);
        }

        if ($this->commandsLoaded) {
            $this->pendingRegisteredCommands = [];
            $this->setArtisan($artisan);
        }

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
     * Add command classes before the console is built. The kernel keeps them for its lifetime.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function addCommands(array $commands): static
    {
        if ($this->artisan !== null) {
            throw new LogicException('The console is already built. Use withCommands() during application setup or registerCommand() for a command instance.');
        }

        $this->commands = array_values(array_unique(array_merge($this->commands, $commands)));

        return $this;
    }

    /**
     * Add command directories before the kernel scans them once at startup.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function addCommandPaths(array $paths): static
    {
        if ($this->loadingCommands || $this->commandsLoaded) {
            throw new LogicException('Command discovery has started. Use withCommands() during application setup.');
        }

        $this->commandPaths = array_values(array_unique(array_merge($this->commandPaths, $paths)));

        return $this;
    }

    /**
     * Add console route files before the kernel loads them once at startup.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function addCommandRoutePaths(array $paths): static
    {
        if ($this->loadingCommands || $this->commandsLoaded) {
            throw new LogicException('Command discovery has started. Use withCommands() during application setup.');
        }

        $this->commandRoutePaths = array_values(array_unique(array_merge($this->commandRoutePaths, $paths)));

        return $this;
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
}
