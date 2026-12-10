<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use DateTimeZone;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Reflector;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Throwable;

use function hash;
use function is_object;
use function is_string;
use function spl_object_id;

class CallbackEvent extends Event
{
    /**
     * Context key prefix for the current callback invocation.
     */
    protected const string CALLBACK_CONTEXT_KEY_PREFIX = '__console.scheduling_callback.';

    /**
     * The callback to call.
     *
     * @var array{class-string|object, string}|callable|string
     */
    protected $callback;

    /**
     * The parameters to pass to the method.
     *
     * @var array<array-key, mixed>
     */
    protected array $parameters;

    /**
     * Create a new event instance.
     *
     * @param array{class-string|object, string}|callable|string $callback
     * @param array<array-key, mixed> $parameters
     * @param null|DateTimeZone|string $timezone
     *
     * @throws InvalidArgumentException
     */
    public function __construct(EventMutex $mutex, $callback, array $parameters = [], $timezone = null)
    {
        if (! is_string($callback) && ! Reflector::isCallable($callback)) {
            throw new InvalidArgumentException(
                'Invalid scheduled callback event. Must be a string or callable.'
            );
        }

        $this->mutex = $mutex;
        $this->callback = $callback;
        $this->parameters = $parameters;
        $this->timezone = $timezone;
    }

    /**
     * Run the callback event.
     *
     * @throws Throwable
     */
    public function run(Container $container): mixed
    {
        CoroutineContext::set($this->callbackContextKey(), [
            'result' => null,
            'exception' => null,
        ]);

        try {
            $exception = null;

            try {
                parent::run($container);
            } catch (Throwable $throwable) {
                $exception = $throwable;
            }

            /** @var array{result: mixed, exception: ?Throwable} $state */
            $state = CoroutineContext::get($this->callbackContextKey());

            if ($exception !== null && Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            if ($state['exception'] !== null) {
                throw $state['exception'];
            }

            if ($exception !== null) {
                throw $exception;
            }

            return $state['result'];
        } finally {
            CoroutineContext::forget($this->callbackContextKey());
        }
    }

    /**
     * Determine if the event should skip because another process is overlapping.
     */
    public function shouldSkipDueToOverlapping(): bool
    {
        return $this->description && parent::shouldSkipDueToOverlapping();
    }

    /**
     * Indicate that the callback should run in the background.
     *
     * @throws RuntimeException
     */
    #[Unsupported('Only command and exec tasks can run in the background.')]
    public function runInBackground(): static
    {
        throw new RuntimeException('Scheduled closures can not be run in the background.');
    }

    /**
     * Run the callback.
     */
    protected function execute(Container $container): int
    {
        try {
            $result = is_object($this->callback)
                ? $container->call([$this->callback, '__invoke'], $this->parameters)
                : $container->call($this->callback, $this->parameters);

            CoroutineContext::set($this->callbackContextKey(), [
                'result' => $result,
                'exception' => null,
            ]);

            return $result === false ? 1 : 0;
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                // Cancellation must unwind the mutex without running failure callbacks.
                throw $e;
            }

            CoroutineContext::set($this->callbackContextKey(), [
                'result' => null,
                'exception' => $e,
            ]);

            return 1;
        }
    }

    /**
     * Do not allow the event to overlap each other.
     *
     * The expiration time of the underlying cache lock may be specified in minutes.
     *
     * @return $this
     *
     * @throws LogicException
     */
    public function withoutOverlapping(int $expiresAt = 1440, bool $releaseOnTerminationSignals = true): static
    {
        if (! isset($this->description)) {
            throw new LogicException(
                "A scheduled event name is required to prevent overlapping. Use the 'name' method before 'withoutOverlapping'."
            );
        }

        return parent::withoutOverlapping($expiresAt, $releaseOnTerminationSignals);
    }

    /**
     * Allow the event to only run on one server for each cron expression.
     *
     * @return $this
     *
     * @throws LogicException
     */
    public function onOneServer(): static
    {
        if (! isset($this->description)) {
            throw new LogicException(
                "A scheduled event name is required to only run on one server. Use the 'name' method before 'onOneServer'."
            );
        }

        return parent::onOneServer();
    }

    /**
     * Get the summary of the event for display.
     */
    public function getSummaryForDisplay(): string
    {
        if (is_string($this->description)) {
            return $this->description;
        }

        return is_string($this->callback) ? $this->callback : 'Callback';
    }

    /**
     * Get the mutex name for the scheduled command.
     */
    public function mutexName(): string
    {
        return 'framework/schedule-' . hash('xxh128', $this->description ?? '');
    }

    /**
     * Clear the mutex for the event.
     */
    protected function removeMutex(): void
    {
        if ($this->description) {
            parent::removeMutex();
        }
    }

    /**
     * Get the context key for this callback event's current invocation.
     */
    protected function callbackContextKey(): string
    {
        return self::CALLBACK_CONTEXT_KEY_PREFIX . spl_object_id($this);
    }
}
