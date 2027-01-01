<?php

declare(strict_types=1);

namespace Hypervel\Console;

use Hypervel\Console\Attributes\Usage;
use Hypervel\Console\Events\AfterExecute;
use Hypervel\Console\Events\AfterHandle;
use Hypervel\Console\Events\BeforeExecute;
use Hypervel\Console\Events\BeforeHandle;
use Hypervel\Console\View\Components\Error;
use Hypervel\Console\View\Components\Factory;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Isolatable;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Coordinator\Constants;
use Hypervel\Coordinator\CoordinatorManager;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Prompts\Prompt;
use Hypervel\Support\Defer\DeferredCallback;
use Hypervel\Support\Defer\DeferredCallbackCollection;
use Hypervel\Support\Number;
use Hypervel\Support\Traits\Macroable;
use LogicException;
use ReflectionClass;
use RuntimeException;
use Swoole\ExitException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\RawInputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_key_exists;
use function array_unique;
use function Hypervel\Coroutine\run;
use function Hypervel\Support\swoole_hook_flags;
use function is_a;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function method_exists;
use function sprintf;
use function trim;

class Command extends SymfonyCommand
{
    use Concerns\CallsCommands;
    use Concerns\ConfiguresPrompts;
    use Concerns\DisableEventDispatcher;
    use Concerns\HasParameters;
    use Concerns\InteractsWithIO;
    use Concerns\InteractsWithSignals;
    use Concerns\PromptsForMissingInput;
    use Macroable;

    /**
     * The command properties that replace configuration attributes.
     * AsCommand can register names and aliases that the constructed command does not recognize.
     */
    private const array UNSUPPORTED_ATTRIBUTES = [
        'Hypervel\Console\Attributes\Signature' => '$signature and $aliases properties',
        'Hypervel\Console\Attributes\Description' => '$description property',
        'Hypervel\Console\Attributes\Help' => '$help property',
        'Hypervel\Console\Attributes\Hidden' => '$hidden property',
        'Hypervel\Console\Attributes\Aliases' => '$aliases property',
        AsCommand::class => '$signature or $name, $description, $help, $aliases and $hidden properties',
    ];

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = null;

    /**
     * The console command name.
     */
    protected ?string $name = null;

    /**
     * The console command description.
     */
    protected string $description = '';

    /**
     * The console command help text.
     */
    protected string $help = '';

    /**
     * Indicates whether the command should be shown in the Artisan command list.
     */
    protected bool $hidden = false;

    /**
     * Indicates whether only one instance of the command can run at any given time.
     */
    protected bool $isolated = false;

    /**
     * The default exit code for isolated commands.
     */
    protected int $isolatedExitCode = self::SUCCESS;

    /**
     * The console command name aliases.
     *
     * @var string[]
     */
    protected array $aliases = [];

    /**
     * Whether to execute in a coroutine environment.
     */
    protected bool $coroutine = true;

    /**
     * The event dispatcher instance.
     */
    protected ?Dispatcher $eventDispatcher = null;

    /**
     * The hook flags for the coroutine.
     */
    protected int $hookFlags = -1;

    /**
     * The exit code of the command.
     */
    protected int $exitCode = self::SUCCESS;

    /**
     * The Hypervel application instance.
     */
    protected ApplicationContract $hypervel;

    public function __construct(?string $name = null)
    {
        $this->name = $name ?? $this->name;

        if ($this->hookFlags < 0) {
            $this->hookFlags = swoole_hook_flags();
        }

        self::ensureSupportedCommandConfiguration(new ReflectionClass($this));

        // We will go ahead and set the name, description, and parameters on console
        // commands just to make things a little easier on the developer. This is
        // so they don't have to all be manually specified in the constructors.
        if (isset($this->signature)) {
            $this->configureUsingFluentDefinition();
        } else {
            parent::__construct($this->name);
        }

        $this->configureUsageFromAttribute();

        $this->addDisableDispatcherOption();

        // Once we have constructed the command, we'll set the description and other
        // related properties of the command. If a signature wasn't used to build
        // the command we'll set the arguments and the options on this command.
        if (! empty($this->description)) {
            $this->setDescription($this->description);
        }

        if (! empty($this->help)) {
            $this->setHelp($this->help);
        }

        $this->setHidden($this->isHidden());

        if (! empty($this->aliases)) {
            // Symfony has already registered any aliases in a pipe-separated name.
            $this->setAliases(array_unique([...$this->getAliases(), ...$this->aliases]));
        }

        if (! isset($this->signature)) {
            $this->specifyParameters();
        }

        $this->configureDefaults();

        if ($this instanceof Isolatable) {
            $this->configureIsolation();
        }
    }

    /**
     * Configure argument/option defaults that can't be expressed as static signature
     * text (e.g. environment-dependent values, or non-string literal defaults such as
     * booleans or integers), by patching the already-built definition.
     */
    protected function configureDefaults(): void
    {
    }

    /**
     * Run the console command.
     */
    public function run(InputInterface $input, OutputInterface $output): int
    {
        $this->output = $output instanceof OutputStyle ? $output : $this->hypervel->make(
            OutputStyle::class,
            ['input' => $input, 'output' => $output]
        );

        $this->components = $this->hypervel->make(Factory::class, ['output' => $this->output]);

        return Prompt::withSavedConfiguration(function () use ($input): int {
            $this->configurePrompts($input);

            try {
                $this->setUpTraits($this->input = $input, $this->output);

                return parent::run($this->input, $this->output);
            } finally {
                $this->untrap();
            }
        });
    }

    /**
     * Configure the console command for isolation.
     */
    protected function configureIsolation(): void
    {
        $this->getDefinition()->addOption(new InputOption(
            'isolated',
            null,
            InputOption::VALUE_OPTIONAL,
            'Do not run the command if another instance of the command is already running',
            $this->isolated
        ));
    }

    /**
     * Reject attributes that would give a command a second source of configuration.
     *
     * @internal
     * @param ReflectionClass<covariant self> $command
     */
    public static function ensureSupportedCommandConfiguration(ReflectionClass $command): void
    {
        foreach ($command->getAttributes() as $attribute) {
            $name = $attribute->getName();

            if (isset(self::UNSUPPORTED_ATTRIBUTES[$name])) {
                throw new LogicException(sprintf(
                    'The #[%s] attribute on [%s] is not supported in Hypervel. Declare the command\'s %s instead.',
                    class_basename($name),
                    $command->name,
                    self::UNSUPPORTED_ATTRIBUTES[$name],
                ));
            }
        }
    }

    /**
     * Configure usage examples for the command from class attributes.
     */
    protected function configureUsageFromAttribute(): void
    {
        $reflection = new ReflectionClass($this);

        foreach ($reflection->getAttributes(Usage::class) as $usage) {
            $this->addUsage($usage->newInstance()->usage);
        }
    }

    /**
     * Configure the console command using a fluent definition.
     */
    protected function configureUsingFluentDefinition(): void
    {
        // @phpstan-ignore argument.type (called only when a signature is set)
        [$name, $arguments, $options] = Parser::parse($this->signature);

        parent::__construct($this->name = $name);

        // After parsing the signature we will spin through the arguments and options
        // and set them on this command. These will already be changed into proper
        // instances of these "InputArgument" and "InputOption" Symfony classes.
        $this->getDefinition()->addArguments($arguments);
        $this->getDefinition()->addOptions($options);
    }

    /**
     * Execute the console command.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->disableDispatcher($input);

        $isolationLock = null;

        if ($this instanceof Isolatable && $this->option('isolated') !== false) {
            $isolationLock = $this->hypervel->make(CommandMutex::class)->acquire($this);

            if ($isolationLock === null) {
                $this->comment(sprintf(
                    'The [%s] command is already running.',
                    $this->getName()
                ));

                return $this->normalizeExitCode((int) (is_numeric($this->option('isolated'))
                    ? $this->option('isolated')
                    : $this->isolatedExitCode));
            }
        }

        $exception = null;
        $runsInOwnCoroutine = $this->coroutine && ! Coroutine::inCoroutine();

        $callback = function () use ($input, $output, $isolationLock, $runsInOwnCoroutine, &$exception): int {
            if ($runsInOwnCoroutine) {
                CoordinatorManager::initialize(Constants::COMMAND_EXIT);
            }

            try {
                if ($this->eventDispatcher?->hasListeners(BeforeExecute::class)) {
                    $this->eventDispatcher->dispatch(new BeforeExecute($this, $input));
                }

                $this->exitCode = $this->executeCommand($input, $output);
            } catch (Throwable $throwable) {
                $exception = $throwable;
                $this->exitCode = self::FAILURE;
            } finally {
                try {
                    if ($this->eventDispatcher?->hasListeners(AfterExecute::class)) {
                        $this->eventDispatcher->dispatch(new AfterExecute(
                            $this,
                            $exception,
                            $input,
                            $this->normalizeExitCode($this->exitCode),
                        ));
                    }
                } catch (Throwable $throwable) {
                    $exception = Coroutine::preferCancellation($exception, $throwable);
                }

                if ($isolationLock !== null) {
                    try {
                        $isolationLock->release();
                    } catch (Throwable $throwable) {
                        $exception = Coroutine::preferCancellation($exception, $throwable);
                    }
                }

                if ($runsInOwnCoroutine && ($exception === null || ! Coroutine::causedByCancellation($exception))) {
                    $container = Container::getInstance();

                    if ($container->resolvedScoped(DeferredCallbackCollection::class)) {
                        try {
                            $container->make(DeferredCallbackCollection::class)
                                ->invokeWhen(fn (DeferredCallback $callback): bool => ($exception === null && $this->normalizeExitCode($this->exitCode) === self::SUCCESS) || $callback->always);
                        } catch (Throwable $throwable) {
                            if ($exception === null || Coroutine::causedByCancellation($throwable)) {
                                $exception = $throwable;
                            }
                        }
                    }
                }

                if ($runsInOwnCoroutine) {
                    // Stop pool maintenance so the owned loop can finish draining application work.
                    CoordinatorManager::until(Constants::COMMAND_EXIT)->resume();
                }
            }

            return $this->exitCode;
        };

        if ($runsInOwnCoroutine) {
            try {
                run($callback, $this->hookFlags);
            } finally {
                CoordinatorManager::clear(Constants::COMMAND_EXIT);
            }
        } else {
            $callback();
        }

        if ($exception) {
            throw $exception;
        }

        return $this->normalizeExitCode($this->exitCode);
    }

    /**
     * Execute one command handler lifecycle.
     *
     * Invocation-wide coroutine entry, isolation, BeforeExecute and AfterExecute
     * dispatch, and ordinary throwable propagation remain owned by execute().
     */
    protected function executeCommand(InputInterface $input, OutputInterface $output): int
    {
        $method = method_exists($this, 'handle') ? 'handle' : '__invoke';

        // A handler that returns nothing leaves the exit code unchanged, so do not carry over an earlier run's status.
        $this->exitCode = self::SUCCESS;

        try {
            if ($this->eventDispatcher?->hasListeners(BeforeHandle::class)) {
                $this->eventDispatcher->dispatch(new BeforeHandle($this, $input));
            }

            // @phpstan-ignore argument.type (the command defines the method it names)
            $statusCode = $this->hypervel->call([$this, $method]);
            if (is_int($statusCode)) {
                $this->exitCode = $statusCode;
            }

            if ($this->eventDispatcher?->hasListeners(AfterHandle::class)) {
                $this->eventDispatcher->dispatch(new AfterHandle($this));
            }
        } catch (ManuallyFailedException $e) {
            $output = $this->output->getOutput();

            // Report on the error stream when there is one, so a command's standard output stays parseable.
            (new Error($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $this->output))
                ->render($e->getMessage());

            return $this->exitCode = static::FAILURE;
        } catch (PromptValidationException) {
            // PromptValidationException is intentional control flow used by ConfiguresPrompts
            // to signal validation failure during tests. It cannot propagate across the
            // coroutine boundary, so it must be caught here and converted to a FAILURE exit code.
            return $this->exitCode = static::FAILURE;
        } catch (ExitException $e) {
            return $this->exitCode = (int) $e->getStatus();
        }

        return $this->exitCode;
    }

    /**
     * Normalize the command exit code.
     */
    protected function normalizeExitCode(int $exitCode): int
    {
        return $exitCode >= 0 && $exitCode <= 255 ? $exitCode : self::INVALID;
    }

    /**
     * Get the strings supplied for a list option.
     *
     * Only omission gives the declared default, or an empty list without one. A bare option, a null,
     * an empty list and a blank entry fail the command, so an empty shell variable cannot widen what
     * the command acts on.
     *
     * @return list<string>
     */
    protected function optionStrings(string $name): array
    {
        return $this->suppliedStrings($this->suppliedInput()->getRawOptions(), $name, $this->option($name), "The --{$name} option requires a value.");
    }

    /**
     * Get the string supplied for an option. Omission gives the declared default, or null without one.
     *
     * A bare option, a null, a list and a blank value fail the command.
     */
    protected function optionString(string $name): ?string
    {
        return $this->suppliedStrings($this->suppliedInput()->getRawOptions(), $name, $this->option($name), "The --{$name} option requires a value.", list: false)[0] ?? null;
    }

    /**
     * Get the whole number supplied for an option. Omission gives the declared default, or null without one.
     *
     * A bare option, a null, a list and anything but decimal digits within the range fail the command,
     * so a typo cannot become zero.
     *
     * @param int<0, max> $minimum
     * @param null|int<0, max> $maximum
     * @return null|int<0, max>
     */
    protected function optionInteger(string $name, int $minimum = 0, ?int $maximum = null): ?int
    {
        $supplied = $this->suppliedInput()->getRawOptions();
        $omitted = ! array_key_exists($name, $supplied);
        $value = $omitted ? $this->option($name) : $supplied[$name];

        if ($omitted && $value === null) {
            return null;
        }

        $integer = Number::tryParseNonNegativeInteger($value);

        if ($integer === null || $integer < $minimum || ($maximum !== null && $integer > $maximum)) {
            $this->fail($maximum === null
                ? "The --{$name} option must be an integer of at least {$minimum}."
                : "The --{$name} option must be an integer between {$minimum} and {$maximum}.");
        }

        return $integer;
    }

    /**
     * Get the strings supplied for a list argument.
     *
     * Only omission gives the declared default, or an empty list without one. A null, an empty list
     * and a blank entry fail the command.
     *
     * @return list<string>
     */
    protected function argumentStrings(string $name): array
    {
        return $this->suppliedStrings($this->suppliedInput()->getRawArguments(), $name, $this->argument($name), "The {$name} argument cannot be blank.");
    }

    /**
     * Get the string supplied for an argument. Omission gives the declared default, or null without one.
     *
     * A null, a list and a blank value fail the command.
     */
    protected function argumentString(string $name): ?string
    {
        return $this->suppliedStrings($this->suppliedInput()->getRawArguments(), $name, $this->argument($name), "The {$name} argument cannot be blank.", list: false)[0] ?? null;
    }

    /**
     * Get the input as bound before defaults were applied, which tells an omitted value from a null.
     */
    private function suppliedInput(): RawInputInterface
    {
        return $this->input instanceof RawInputInterface
            ? $this->input
            : throw new LogicException('Reading supplied input requires an input that implements [' . RawInputInterface::class . '].');
    }

    /**
     * Get an input value as nonblank strings, failing the command for anything else.
     *
     * A declared default is held to the same rules as a supplied value.
     *
     * @param array<array-key, mixed> $supplied the input's raw arguments or options
     * @param mixed $resolved the value the input resolved, which is the declared default when nothing was supplied
     * @return list<string>
     */
    private function suppliedStrings(array $supplied, string $name, mixed $resolved, string $error, bool $list = true): array
    {
        $omitted = ! array_key_exists($name, $supplied);
        $value = $omitted ? $resolved : $supplied[$name];

        if ($omitted && ($value === null || $value === [])) {
            return [];
        }

        if (is_array($value) && (! $list || $value === [])) {
            $this->fail($error);
        }

        $strings = [];

        foreach (is_array($value) ? $value : [$value] as $entry) {
            if (! is_string($entry) || trim($entry) === '') {
                $this->fail($error);
            }

            $strings[] = $entry;
        }

        return $strings;
    }

    /**
     * Fail the command manually.
     *
     * @throws ManuallyFailedException|Throwable
     */
    public function fail(string|Throwable|null $exception = null): never
    {
        $exception ??= 'Command failed manually.';

        if (is_string($exception)) {
            $exception = new ManuallyFailedException($exception);
        }

        throw $exception;
    }

    /**
     * Resolve the console command instance for the given command.
     */
    protected function resolveCommand(SymfonyCommand|string $command): SymfonyCommand
    {
        if (is_string($command)) {
            if (! is_a($command, SymfonyCommand::class, true)) {
                // @phpstan-ignore method.nonObject (a command that calls another by name runs inside a console application)
                $command = clone $this->getApplication()->find($command);
            } else {
                $command = clone $this->hypervel->make($command);
            }
        } else {
            $command = clone $command;
        }

        $command->setApplication($this->getApplication());

        if ($command instanceof self) {
            $command->setHypervel($this->getHypervel());
        }

        return $command;
    }

    /**
     * Determine if the command is hidden.
     */
    public function isHidden(): bool
    {
        return $this->hidden;
    }

    /**
     * Set whether the command is hidden.
     */
    public function setHidden(bool $hidden = true): static
    {
        parent::setHidden($this->hidden = $hidden);

        return $this;
    }

    /**
     * Get the Hypervel application instance.
     *
     * @throws RuntimeException
     */
    public function getHypervel(): ApplicationContract
    {
        if (! isset($this->hypervel)) {
            throw new RuntimeException('The Hypervel application instance has not been set on this command.');
        }

        return $this->hypervel;
    }

    /**
     * Set the Hypervel application instance.
     */
    public function setHypervel(ApplicationContract $hypervel): void
    {
        $this->hypervel = $hypervel;
    }

    /**
     * Set up the traits used by the command.
     *
     * @return array<string, string>
     */
    protected function setUpTraits(InputInterface $input, OutputInterface $output): array
    {
        $uses = class_uses_recursive(static::class);

        foreach ($uses as $trait) {
            if (method_exists($this, $method = 'setUp' . class_basename($trait))) {
                $this->{$method}($input, $output);
            }
        }

        return $uses;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
