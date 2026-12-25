<?php

declare(strict_types=1);

namespace Hypervel\Log;

use Closure;
use DateTimeImmutable;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Log\Events\MessageLogged;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Traits\Conditionable;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Stringable;
use WeakMap;

use function array_diff_key;
use function array_flip;
use function array_replace;
use function is_array;
use function method_exists;
use function var_export;

class Logger implements LoggerInterface
{
    use Conditionable;

    /**
     * Named variants share a key until the last wrapper for this channel is released.
     */
    private readonly object $family;

    /**
     * The partial records handlers are asked about, by PSR-3 level name.
     *
     * @var array<string, LogRecord>
     */
    private array $levelRecords = [];

    /**
     * Create a new log writer instance.
     */
    public function __construct(
        protected LoggerInterface $logger,
        protected ?Dispatcher $dispatcher = null,
        private readonly bool $shareContext = false,
    ) {
        $this->family = new stdClass;

        if ($this->logger instanceof Monolog) {
            // Monolog's fallback detector is instance-global outside Fibers.
            // The wrapper below tracks recursion in coroutine-local state.
            $this->logger->useLoggingLoopDetection(false);
        }
    }

    /**
     * Log an emergency message to the logs.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function emergency(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog(__FUNCTION__, $message, $context);
    }

    /**
     * Log an alert message to the logs.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function alert(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog(__FUNCTION__, $message, $context);
    }

    /**
     * Log a critical message to the logs.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function critical(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog(__FUNCTION__, $message, $context);
    }

    /**
     * Log an error message to the logs.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function error(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog(__FUNCTION__, $message, $context);
    }

    /**
     * Log a warning message to the logs.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function warning(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog(__FUNCTION__, $message, $context);
    }

    /**
     * Log a notice to the logs.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function notice(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog(__FUNCTION__, $message, $context);
    }

    /**
     * Log an informational message to the logs.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function info(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog(__FUNCTION__, $message, $context);
    }

    /**
     * Log a debug message to the logs.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function debug(Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog(__FUNCTION__, $message, $context);
    }

    /**
     * Log a message to the logs.
     *
     * @param string $level
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    public function log($level, Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog($level, $message, $context);
    }

    /**
     * Dynamically pass log calls into the writer.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     * @param array<array-key, mixed> $context
     */
    public function write(string $level, Arrayable|Jsonable|Stringable|array|string $message, array $context = []): void
    {
        $this->writeLog($level, $message, $context);
    }

    /**
     * Write a message to the log.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     * @param array<array-key, mixed> $context
     */
    protected function writeLog(string $level, Arrayable|Jsonable|Stringable|array|string $message, array $context): void
    {
        if ($this->logger::class === Monolog::class
            ? ! $this->hasHandlerFor($this->logger, $level)
            : method_exists($this->logger, 'isHandling') && ! $this->logger->isHandling($level)
        ) {
            return;
        }

        $state = $this->state();
        ++$state->depth;

        try {
            if ($state->depth === 3) {
                $this->logger->warning(
                    'A possible infinite logging loop was detected and aborted. It appears some of your handler code is triggering logging, see the previous log record for a hint as to what may be the cause.'
                );

                return;
            }

            // Depth four is reserved for logging the warning above.
            if ($state->depth >= 5) {
                return;
            }

            $message = $this->formatMessage($message);
            if ($state->context !== []) {
                $context = $context === [] ? $state->context : array_replace($state->context, $context);
            }

            $this->logger->{$level}($message, $context);

            $this->fireLogEvent($level, $message, $context);
        } finally {
            --$state->depth;
        }
    }

    /**
     * Determine whether a handler of the stock Monolog logger accepts the given level.
     *
     * Monolog's own check builds a date and a record on every call. Handlers only read the level.
     */
    private function hasHandlerFor(Monolog $logger, string $level): bool
    {
        $record = $this->levelRecords[$level] ?? null;

        if ($record === null) {
            // Other spellings Monolog accepts share the record of the level they name.
            // @phpstan-ignore argument.type (Monolog rejects a level it does not know)
            $monologLevel = Monolog::toMonologLevel($level);
            $record = $this->levelRecords[$monologLevel->toPsrLogLevel()] ??= new LogRecord(
                new DateTimeImmutable,
                $logger->getName(),
                $monologLevel,
                '',
            );
        }

        foreach ($logger->getHandlers() as $handler) {
            if ($handler->isHandling($record)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return a named variant of the logger.
     *
     * @throws RuntimeException
     */
    public function withName(string $name): self
    {
        if (! $this->logger instanceof Monolog) {
            throw new RuntimeException('Named loggers are only supported by Monolog drivers.');
        }

        $logger = clone $this;
        $logger->logger = $this->logger->withName($name);
        $logger->levelRecords = [];

        return $logger;
    }

    /**
     * Add context to all future logs.
     *
     * @param array<array-key, mixed> $context
     * @return $this
     */
    public function withContext(array $context = []): self
    {
        if ($context === []) {
            return $this;
        }

        $state = $this->state();
        $state->context = array_replace($state->context, $context);

        return $this;
    }

    /**
     * Flush the log context on all currently resolved channels.
     *
     * @param null|array<int, int|string> $keys
     * @return $this
     */
    public function withoutContext(?array $keys = null): self
    {
        $state = $this->existingState();
        if ($state === null) {
            return $this;
        }

        if (is_array($keys)) {
            $state->context = array_diff_key($state->context, array_flip($keys));
        } else {
            $state->context = [];
        }

        return $this;
    }

    /**
     * Get the existing context array.
     *
     * @return array<array-key, mixed>
     */
    public function getContext(): array
    {
        return $this->existingState()->context ?? [];
    }

    /**
     * Seed a cached channel with this request's shared context even if another request created it.
     */
    private function existingState(): ?LoggerState
    {
        $log = LogState::existing();
        if ($state = $log->channels[$this->family] ?? null) {
            return $state;
        }

        return $this->shareContext && ! empty($log->shared) ? $this->state() : null;
    }

    /**
     * Get the state for this logger family in the current coroutine.
     */
    protected function state(): LoggerState
    {
        $state = LogState::current();
        $state->channels ??= new WeakMap;

        return $state->channels[$this->family] ??= new LoggerState($this->shareContext ? $state->shared : []);
    }

    /**
     * Register a new callback handler for when a log event is triggered.
     *
     * When the dispatcher is the application's worker-shared dispatcher,
     * per-request registration persists and affects subsequent requests.
     *
     * @throws RuntimeException
     */
    public function listen(Closure $callback): void
    {
        if (! isset($this->dispatcher)) {
            throw new RuntimeException('Events dispatcher has not been set.');
        }

        $this->dispatcher->listen(MessageLogged::class, $callback);
    }

    /**
     * Fire a log event.
     *
     * @param array<array-key, mixed> $context
     */
    protected function fireLogEvent(string $level, string $message, array $context = []): void
    {
        // Avoid dispatching the event multiple times if our logger instance is the LogManager...
        if ($this->logger instanceof LogManager
            && $this->logger->getEventDispatcher() !== null) {
            return;
        }

        // If the event dispatcher is set, we will pass along the parameters to the
        // log listeners. These are useful for building profilers or other tools
        // that aggregate all of the log messages for a given "request" cycle.
        if ($this->dispatcher?->hasListeners(MessageLogged::class)) {
            $extra = ContextRepository::hasInstance()
                ? ContextRepository::getInstance()->all()
                : [];

            $this->dispatcher->dispatch(new MessageLogged($level, $message, $context, $extra));
        }
    }

    /**
     * Format the parameters for the logger.
     *
     * @param array<array-key, mixed>|Arrayable|Jsonable|string|Stringable $message
     */
    protected function formatMessage(Arrayable|Jsonable|Stringable|array|string $message): string
    {
        return match (true) {
            is_array($message) => var_export($message, true),
            $message instanceof Jsonable => $message->toJson(),
            $message instanceof Arrayable => var_export($message->toArray(), true),
            default => (string) $message,
        };
    }

    /**
     * Get the underlying logger implementation.
     */
    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Get the event dispatcher instance.
     */
    public function getEventDispatcher(): ?Dispatcher
    {
        return $this->dispatcher;
    }

    /**
     * Set the event dispatcher instance.
     *
     * Persists on the cached logger for the worker lifetime;
     * per-request use races across coroutines.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function setEventDispatcher(Dispatcher $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * Dynamically proxy method calls to the underlying logger.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->logger->{$method}(...$parameters);
    }
}
