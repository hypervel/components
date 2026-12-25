<?php

declare(strict_types=1);

namespace Hypervel\Log;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Log\ContextLogProcessor;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Log\Context\ResolvedContextLogProcessor;
use Hypervel\Log\Handlers\FingersCrossedHandler;
use Hypervel\Log\Handlers\RotatingFileHandler;
use Hypervel\Log\Handlers\StreamHandler;
use Hypervel\Log\Handlers\WhatFailureGroupHandler;
use Hypervel\Log\Processors\UidProcessor;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\RebindsCallbacksToSelf;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Handler\FingersCrossedHandler as MonologFingersCrossedHandler;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\RotatingFileHandler as MonologRotatingFileHandler;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Handler\StreamHandler as MonologStreamHandler;
use Monolog\Handler\SyslogHandler;
use Monolog\Handler\WhatFailureGroupHandler as MonologWhatFailureGroupHandler;
use Monolog\Logger as Monolog;
use Monolog\Processor\ProcessorInterface;
use Monolog\Processor\PsrLogMessageProcessor;
use Monolog\Processor\UidProcessor as MonologUidProcessor;
use Psr\Log\LoggerInterface;
use ReflectionException;
use RuntimeException;
use Stringable;
use Throwable;
use UnitEnum;

use function array_merge;
use function array_replace;
use function explode;
use function get_class;
use function Hypervel\Support\enum_value;
use function is_a;
use function is_callable;
use function is_string;
use function method_exists;
use function str_contains;
use function strlen;
use function trim;
use function ucfirst;

/**
 * @mixin Logger
 */
class LogManager implements LoggerInterface
{
    use ParsesLogConfiguration;
    use RebindsCallbacksToSelf;

    /**
     * The array of resolved channels.
     *
     * @var array<array-key, Logger>
     */
    protected array $channels = [];

    /**
     * The registered custom driver creators.
     *
     * @var array<string, Closure>
     */
    protected array $customCreators = [];

    /**
     * The standard date format to use when writing logs.
     */
    protected string $dateFormat = 'Y-m-d H:i:s';

    /**
     * Create a new Log manager instance.
     */
    public function __construct(
        protected Application $app
    ) {
    }

    /**
     * Build an on-demand log channel.
     *
     * @param array<string, mixed> $config
     */
    public function build(array $config): LoggerInterface
    {
        return $this->createLogger('ondemand', $config);
    }

    /**
     * Create a new, on-demand aggregate logger instance.
     *
     * @param array<int, null|LoggerInterface|string|UnitEnum> $channels
     */
    public function stack(array $channels, ?string $channel = null): LoggerInterface
    {
        $monolog = $this->createStackDriver([
            'channels' => $channels,
            'name' => $channel,
        ]);

        // On-demand stacks bypass get(), so push the propagated context
        // processor here to ensure it's present on every final logger.
        if ($monolog instanceof Monolog) {
            $monolog->pushProcessor($this->makeContextProcessor());
        }

        return (new Logger(
            $monolog,
            $this->app->make('events')
        ))->withContext($this->sharedContext());
    }

    /**
     * Get a log channel instance.
     */
    public function channel(UnitEnum|string|null $channel = null): LoggerInterface
    {
        return $this->driver($channel);
    }

    /**
     * Get a log driver instance.
     */
    public function driver(UnitEnum|string|null $driver = null): LoggerInterface
    {
        if ($driver instanceof UnitEnum) {
            $driver = (string) enum_value($driver);
        }

        return $this->get($this->parseDriver($driver));
    }

    /**
     * Attempt to get the log from the local cache.
     *
     * @param null|array<string, mixed> $config
     */
    protected function get(?string $name, ?array $config = null): LoggerInterface
    {
        if (isset($this->channels[$name])) {
            return $this->channels[$name];
        }

        return $this->createLogger($name, $config, true);
    }

    /**
     * Create a configured logger, optionally retaining a named channel.
     *
     * @param null|array<string, mixed> $config
     */
    protected function createLogger(?string $name, ?array $config = null, bool $cache = false): LoggerInterface
    {
        try {
            $config ??= $this->configurationFor($name);

            if ($config === null) {
                throw new InvalidArgumentException("Log [{$name}] is not defined.");
            }

            $logger = $this->tap(
                $config,
                new Logger($this->resolve($name, $config), $this->app->make('events'), $cache)
            )->withContext($this->sharedContext());

            $underlyingLogger = $logger->getLogger();

            if (method_exists($underlyingLogger, 'pushProcessor')) {
                $underlyingLogger->pushProcessor($this->makeContextProcessor());
            }

            if ($cache) {
                $this->channels[$name] = $logger;
            }

            return $logger;
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            return tap($this->createEmergencyLogger(), function ($logger) use ($e) {
                $logger->emergency('Unable to create configured logger. Using emergency logger.', [
                    'exception' => $e,
                ]);
            });
        }
    }

    /**
     * Apply the configured taps for the logger.
     *
     * @param array<string, mixed> $config
     */
    protected function tap(array $config, Logger $logger): Logger
    {
        foreach ($config['tap'] ?? [] as $tap) {
            [$class, $arguments] = $this->parseTap($tap);

            $this->app->make($class)->__invoke($logger, ...explode(',', $arguments));
        }

        return $logger;
    }

    /**
     * Parse the given tap class string into a class name and arguments string.
     *
     * @return array{string, string}
     */
    protected function parseTap(string $tap): array
    {
        return str_contains($tap, ':') ? explode(':', $tap, 2) : [$tap, ''];
    }

    /**
     * Create an emergency log handler to avoid white screens of death.
     */
    protected function createEmergencyLogger(): LoggerInterface
    {
        $config = $this->configurationFor('emergency');

        $handler = new StreamHandler(
            $config['path'] ?? 'php://stdout',
            $this->level(['level' => 'debug'])
        );

        return new Logger(
            new Monolog('hypervel', $this->prepareHandlers([$handler])),
            $this->app->make('events')
        );
    }

    /**
     * Resolve the given log instance by name.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    protected function resolve(?string $name, array $config): LoggerInterface
    {
        if (isset($this->customCreators[$config['driver']])) {
            return $this->callCustomCreator($config);
        }

        $driverMethod = 'create' . ucfirst($config['driver']) . 'Driver';

        if (method_exists($this, $driverMethod)) {
            return $this->{$driverMethod}($config);
        }

        throw new InvalidArgumentException("Driver [{$config['driver']}] is not supported.");
    }

    /**
     * Call a custom driver creator.
     *
     * @param array<string, mixed> $config
     */
    protected function callCustomCreator(array $config): mixed
    {
        return $this->customCreators[$config['driver']]($this->app, $config);
    }

    /**
     * Create a custom log driver instance.
     *
     * @param array<string, mixed> $config
     */
    protected function createCustomDriver(array $config): LoggerInterface
    {
        $factory = is_callable($via = $config['via']) ? $via : $this->app->make($via);

        return $factory($config);
    }

    /**
     * Create an aggregate log driver instance.
     *
     * @param array<string, mixed> $config
     */
    protected function createStackDriver(array $config): LoggerInterface
    {
        if (is_string($config['channels'])) {
            $config['channels'] = explode(',', $config['channels']);
        }

        $handlers = [];
        $processors = [];

        foreach ($config['channels'] as $channel) {
            $logger = $channel instanceof LoggerInterface
                ? $channel
                : $this->channel($channel);

            while ($logger instanceof Logger) {
                $logger = $logger->getLogger();
            }

            if (! $logger instanceof Monolog) {
                throw new InvalidArgumentException('Log stack channels must use a Monolog logger.');
            }

            foreach ($logger->getHandlers() as $handler) {
                $handlers[] = $handler;
            }

            foreach ($logger->getProcessors() as $processor) {
                // Filter out the wrapped context processor from constituent channels.
                // Each constituent already had one pushed by get(); without filtering,
                // the stack would accumulate duplicates from every constituent.
                if (! $processor instanceof ResolvedContextLogProcessor) {
                    $processors[] = $processor;
                }
            }
        }

        if ($config['ignore_exceptions'] ?? false) {
            $handlers = [new WhatFailureGroupHandler($handlers)];
        }

        return new Monolog($this->parseChannel($config), $handlers, $processors);
    }

    /**
     * Create an instance of the single file log driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createSingleDriver(array $config): LoggerInterface
    {
        return new Monolog($this->parseChannel($config), [
            $this->prepareHandler(
                new StreamHandler(
                    $config['path'],
                    $this->level($config),
                    $config['bubble'] ?? true,
                    $config['permission'] ?? null,
                    $config['locking'] ?? false
                ),
                $config
            ),
        ], $config['replace_placeholders'] ?? false ? [new PsrLogMessageProcessor] : []);
    }

    /**
     * Create an instance of the daily file log driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createDailyDriver(array $config): LoggerInterface
    {
        return $this->createRotatingDriver(
            $config,
            RotatingFileHandler::FILE_PER_DAY,
            $config['max_files'] ?? $config['days'] ?? 7,
        );
    }

    /**
     * Create an instance of the monthly file log driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createMonthlyDriver(array $config): LoggerInterface
    {
        return $this->createRotatingDriver(
            $config,
            RotatingFileHandler::FILE_PER_MONTH,
            $config['max_files'] ?? 3,
        );
    }

    /**
     * Create an instance of a rotating file log driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createRotatingDriver(array $config, string $dateFormat, int $maxFiles): LoggerInterface
    {
        return new Monolog($this->parseChannel($config), [
            $this->prepareHandler(new RotatingFileHandler(
                $config['path'],
                $maxFiles,
                $this->level($config),
                $config['bubble'] ?? true,
                $config['permission'] ?? null,
                $config['locking'] ?? false,
                $dateFormat,
            ), $config),
        ], $config['replace_placeholders'] ?? false ? [new PsrLogMessageProcessor] : []);
    }

    /**
     * Create an instance of the Slack log driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createSlackDriver(array $config): LoggerInterface
    {
        return new Monolog($this->parseChannel($config), [
            $this->prepareHandler(new SlackWebhookHandler(
                $config['url'],
                $config['channel'] ?? null,
                $config['username'] ?? 'Hypervel',
                $config['attachment'] ?? true,
                $config['emoji'] ?? ':boom:',
                $config['short'] ?? false,
                $config['context'] ?? true,
                $this->level($config),
                $config['bubble'] ?? true,
                $config['exclude_fields'] ?? []
            ), $config),
        ], $config['replace_placeholders'] ?? false ? [new PsrLogMessageProcessor] : []);
    }

    /**
     * Create an instance of the syslog log driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createSyslogDriver(array $config): LoggerInterface
    {
        return new Monolog($this->parseChannel($config), [
            $this->prepareHandler(new SyslogHandler(
                Str::snake($this->app->make('config')->string('app.name'), '-'),
                $config['facility'] ?? LOG_USER,
                $this->level($config)
            ), $config),
        ], $config['replace_placeholders'] ?? false ? [new PsrLogMessageProcessor] : []);
    }

    /**
     * Create an instance of the "error log" log driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createErrorlogDriver(array $config): LoggerInterface
    {
        return new Monolog($this->parseChannel($config), [
            $this->prepareHandler(new ErrorLogHandler(
                $config['type'] ?? ErrorLogHandler::OPERATING_SYSTEM,
                $this->level($config)
            )),
        ], $config['replace_placeholders'] ?? false ? [new PsrLogMessageProcessor] : []);
    }

    /**
     * Create an instance of any handler available in Monolog.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    protected function createMonologDriver(array $config): LoggerInterface
    {
        if (! is_a($config['handler'], HandlerInterface::class, true)) {
            throw new InvalidArgumentException(
                $config['handler'] . ' must be an instance of ' . HandlerInterface::class
            );
        }

        (new Collection($config['processors'] ?? []))->each(function ($processor) {
            $processor = $processor['processor'] ?? $processor;

            if (! is_a($processor, ProcessorInterface::class, true)) {
                throw new InvalidArgumentException(
                    $processor . ' must be an instance of ' . ProcessorInterface::class
                );
            }
        });

        $with = array_merge(
            ['level' => $this->level($config)],
            $config['with'] ?? [],
            $config['handler_with'] ?? []
        );

        // Use coroutine-safe handlers unless the application supplies its own implementation.
        $handlerClass = $config['handler'];
        // @phpstan-ignore argument.type (the handler option is a class name)
        if (! $this->app->bound($handlerClass)) {
            $handlerClass = match ($handlerClass) {
                MonologStreamHandler::class => StreamHandler::class,
                MonologRotatingFileHandler::class => RotatingFileHandler::class,
                MonologFingersCrossedHandler::class => FingersCrossedHandler::class,
                MonologWhatFailureGroupHandler::class => WhatFailureGroupHandler::class,
                default => $handlerClass,
            };
        }

        $handler = $this->prepareHandler(
            // @phpstan-ignore argument.type (the handler option is a class name)
            $this->app->make($handlerClass, $with),
            $config
        );

        $processors = (new Collection($config['processors'] ?? []))
            ->map(function ($processor) {
                $resolved = $this->app->make(
                    $processor['processor'] ?? $processor,
                    $processor['with'] ?? []
                );

                return get_class($resolved) === MonologUidProcessor::class
                    // @phpstan-ignore argument.type (Monolog's identifier has 1 to 32 characters)
                    ? new UidProcessor(strlen($resolved->getUid()))
                    : $resolved;
            })
            ->toArray();

        return new Monolog(
            $this->parseChannel($config),
            [$handler],
            $processors,
        );
    }

    /**
     * Prepare the handlers for usage by Monolog.
     *
     * @param list<HandlerInterface> $handlers
     * @return list<HandlerInterface>
     */
    protected function prepareHandlers(array $handlers): array
    {
        foreach ($handlers as $key => $handler) {
            $handlers[$key] = $this->prepareHandler($handler);
        }

        return $handlers;
    }

    /**
     * Prepare the handler for usage by Monolog.
     *
     * @param array<string, mixed> $config
     */
    protected function prepareHandler(HandlerInterface $handler, array $config = []): HandlerInterface
    {
        if (isset($config['action_level'])) {
            $handler = new FingersCrossedHandler(
                $handler,
                $this->actionLevel($config),
                0,
                true,
                $config['stop_buffering'] ?? true
            );
        }

        if (! $handler instanceof FormattableHandlerInterface) {
            return $handler;
        }

        if (! isset($config['formatter'])) {
            $handler->setFormatter($this->formatter());
        } elseif ($config['formatter'] !== 'default') {
            $handler->setFormatter($this->app->make($config['formatter'], $config['formatter_with'] ?? []));
        }

        return $handler;
    }

    /**
     * Get a Monolog formatter instance.
     */
    protected function formatter(): FormatterInterface
    {
        return new LineFormatter(null, $this->dateFormat, true, true, true);
    }

    /**
     * Create a wrapped context log processor.
     *
     * Wrapping in ResolvedContextLogProcessor allows createStackDriver()
     * to filter out context processors from constituent channels regardless
     * of how the processor was bound (class, closure, or custom callable).
     */
    protected function makeContextProcessor(): ResolvedContextLogProcessor
    {
        return new ResolvedContextLogProcessor(
            $this->app->make(ContextLogProcessor::class)
        );
    }

    /**
     * Share context across channels and stacks.
     *
     * @param array<array-key, mixed> $context
     * @return $this
     */
    public function shareContext(array $context): self
    {
        if ($context === []) {
            return $this;
        }

        foreach ($this->channels as $channel) {
            $channel->withContext($context);
        }

        $state = LogState::current();
        $state->shared = array_replace($state->shared, $context);

        return $this;
    }

    /**
     * The context shared across channels and stacks.
     *
     * @return array<array-key, mixed>
     */
    public function sharedContext(): array
    {
        return LogState::existing()->shared ?? [];
    }

    /**
     * Flush the log context on all currently resolved channels.
     *
     * @param null|array<int, int|string> $keys
     * @return $this
     */
    public function withoutContext(?array $keys = null): self
    {
        foreach ($this->channels as $channel) {
            if (method_exists($channel, 'withoutContext')) {
                $channel->withoutContext($keys);
            }
        }

        return $this;
    }

    /**
     * Flush the shared context.
     *
     * @return $this
     */
    public function flushSharedContext(): self
    {
        if ($state = LogState::existing()) {
            $state->shared = [];
        }

        return $this;
    }

    /**
     * Get fallback log channel name.
     */
    protected function getFallbackChannelName(): string
    {
        return $this->app->bound('env') ? $this->app->environment() : 'production';
    }

    /**
     * Get the log connection configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function configurationFor(?string $name): ?array
    {
        return $this->app->make('config')->nullableArray("logging.channels.{$name}", null);
    }

    /**
     * Get the default log driver name.
     */
    public function getDefaultDriver(): ?string
    {
        return $this->app->make('config')->nullableString('logging.default');
    }

    /**
     * Set the default log driver name.
     *
     * Mutates process-global config; per-request use races across coroutines.
     */
    #[BootOnly]
    public function setDefaultDriver(UnitEnum|string $name): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $this->app->make('config')->set('logging.default', $name);
    }

    /**
     * Register a custom driver creator Closure.
     *
     * Anonymous closures run in this manager's class scope; non-static closures
     * also receive the manager as $this.
     *
     * The callback persists in the singleton's customCreators array for the
     * worker lifetime and applies to every subsequent channel resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $driver, Closure $callback): static
    {
        try {
            $callback = $this->bindCallbackToSelf($callback)
                ?? throw new RuntimeException('Unable to bind custom driver callback');
        } catch (ReflectionException $e) {
            throw new RuntimeException('Unable to bind custom driver callback', previous: $e);
        }

        $this->customCreators[$driver] = $callback;

        return $this;
    }

    /**
     * Unset the given channel instance.
     *
     * Mutates the singleton's channel cache; concurrent coroutines may
     * already hold a reference to the channel and next resolution will
     * rebuild with fresh handlers (file handles, etc.).
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetChannel(UnitEnum|string|null $driver = null): void
    {
        if ($driver instanceof UnitEnum) {
            $driver = (string) enum_value($driver);
        }

        $driver = $this->parseDriver($driver);

        if (isset($this->channels[$driver])) {
            unset($this->channels[$driver]);
        }
    }

    /**
     * Parse the driver name.
     */
    protected function parseDriver(?string $driver): ?string
    {
        $driver ??= $this->getDefaultDriver();

        if ($driver === null && $this->app->runningUnitTests()) {
            $driver = 'null';
        }

        if ($driver === null) {
            return null;
        }

        return trim($driver);
    }

    /**
     * Get all of the resolved log channels.
     *
     * @return array<array-key, Logger>
     */
    public function getChannels(): array
    {
        return $this->channels;
    }

    /**
     * System is unusable.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function emergency(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        // @phpstan-ignore argument.type (channels are wrapped in the framework logger, which formats array and object messages)
        $this->driver()->emergency($message, $context);
    }

    /**
     * Action must be taken immediately.
     *
     * Example: Entire website down, database unavailable, etc. This should
     * trigger the SMS alerts and wake you up.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function alert(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        // @phpstan-ignore argument.type (channels are wrapped in the framework logger, which formats array and object messages)
        $this->driver()->alert($message, $context);
    }

    /**
     * Critical conditions.
     *
     * Example: Application component unavailable, unexpected exception.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function critical(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        // @phpstan-ignore argument.type (channels are wrapped in the framework logger, which formats array and object messages)
        $this->driver()->critical($message, $context);
    }

    /**
     * Runtime errors that do not require immediate action but should typically
     * be logged and monitored.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function error(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        // @phpstan-ignore argument.type (channels are wrapped in the framework logger, which formats array and object messages)
        $this->driver()->error($message, $context);
    }

    /**
     * Exceptional occurrences that are not errors.
     *
     * Example: Use of deprecated APIs, poor use of an API, undesirable things
     * that are not necessarily wrong.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function warning(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        // @phpstan-ignore argument.type (channels are wrapped in the framework logger, which formats array and object messages)
        $this->driver()->warning($message, $context);
    }

    /**
     * Normal but significant events.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function notice(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        // @phpstan-ignore argument.type (channels are wrapped in the framework logger, which formats array and object messages)
        $this->driver()->notice($message, $context);
    }

    /**
     * Interesting events.
     *
     * Example: User logs in, SQL logs.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function info(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        // @phpstan-ignore argument.type (channels are wrapped in the framework logger, which formats array and object messages)
        $this->driver()->info($message, $context);
    }

    /**
     * Detailed debug information.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function debug(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        // @phpstan-ignore argument.type (channels are wrapped in the framework logger, which formats array and object messages)
        $this->driver()->debug($message, $context);
    }

    /**
     * Logs with an arbitrary level.
     *
     * @param string $level
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function log($level, Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        // @phpstan-ignore argument.type (channels are wrapped in the framework logger, which formats array and object messages)
        $this->driver()->log($level, $message, $context);
    }

    /**
     * Set the application instance used by the manager.
     *
     * Swaps the singleton's Application reference; per-request use races
     * across coroutines and breaks every concurrent request resolving services
     * through this manager.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setApplication(Application $app): static
    {
        $this->app = $app;

        return $this;
    }

    /**
     * Dynamically call the default driver instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->driver()->{$method}(...$parameters);
    }
}
