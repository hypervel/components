<?php

declare(strict_types=1);

namespace Hypervel\Console\Scheduling;

use Closure;
use DateTimeZone;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Str;
use LogicException;
use ReflectionFunction;
use RuntimeException;
use Throwable;

use function is_array;
use function is_object;
use function is_string;
use function spl_object_id;
use function sprintf;

class CallbackEvent extends Event
{
    /**
     * Context key prefix for the current callback invocation.
     */
    protected const string CALLBACK_CONTEXT_KEY_PREFIX = '__console.scheduling_callback.';

    public ?string $description = null {
        set {
            $name = $value === '' ? null : $value;
            if ($name === null && ($this->withoutOverlapping || $this->onOneServer)) {
                throw new LogicException('A scheduled callback needs a name while locking is enabled.');
            }

            $this->description = $name;
        }
    }

    /**
     * The callback to call.
     *
     * @var callable|string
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
     * @param array<array-key, mixed> $parameters
     * @param null|DateTimeZone|string $timezone
     */
    public function __construct(EventMutex $mutex, callable|string $callback, array $parameters = [], $timezone = null)
    {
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

    protected function usesOverlapMutex(): bool
    {
        return $this->description !== null && parent::usesOverlapMutex();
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
                // @phpstan-ignore argument.type (an invokable object and __invoke form a callable)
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
     * @param positive-int $expiresAt lock lifetime in minutes
     *
     * @return $this
     *
     * @throws LogicException
     */
    public function withoutOverlapping(int $expiresAt = 1440, bool $releaseOnTerminationSignals = true): static
    {
        if ($this->description === null) {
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
        if ($this->description === null) {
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
        return $this->description ?? (is_string($this->callback) ? $this->callback : 'Callback');
    }

    public function getSummaryForListing(string $basePath): string
    {
        if ($this->description !== null) {
            return $this->description;
        }

        $callback = $this->callback;

        if ($callback instanceof Closure) {
            $function = new ReflectionFunction($callback);

            return sprintf(
                'Closure at: %s:%s',
                Str::replaceStart($basePath . DIRECTORY_SEPARATOR, '', $function->getFileName() ?: ''),
                $function->getStartLine()
            );
        }

        if (is_array($callback)) {
            [$target, $method] = $callback;

            return sprintf('Closure at: %s::%s', is_string($target) ? $target : $target::class, $method);
        }

        return is_object($callback)
            ? sprintf('Closure at: %s::__invoke', $callback::class)
            : $this->getSummaryForDisplay();
    }

    protected function mutexIdentity(): string
    {
        return $this->description ?? '';
    }

    /**
     * Get the context key for this callback event's current invocation.
     */
    protected function callbackContextKey(): string
    {
        return self::CALLBACK_CONTEXT_KEY_PREFIX . spl_object_id($this);
    }
}
