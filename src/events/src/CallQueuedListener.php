<?php

declare(strict_types=1);

namespace Hypervel\Events;

use AllowDynamicProperties;
use DateTimeInterface;
use Hypervel\Bus\Queueable;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Repository as Cache;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Queue\InteractsWithQueue;
use Throwable;
use UnitEnum;

use function array_map;
use function array_merge;
use function array_values;
use function is_object;
use function method_exists;

#[AllowDynamicProperties]
class CallQueuedListener implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * The listener class name.
     *
     * @var class-string
     */
    public string $class;

    /**
     * The listener method.
     */
    public string $method;

    /**
     * The data to be passed to the listener.
     *
     * @var array<array-key, mixed>
     */
    public array $data;

    /**
     * The number of times the job may be attempted.
     */
    public ?int $tries = null;

    /**
     * The maximum number of exceptions allowed, regardless of attempts.
     */
    public ?int $maxExceptions = null;

    /**
     * The number of seconds to wait before retrying a job that encountered an uncaught exception.
     *
     * @var null|array<int, int>|int
     */
    public array|int|null $backoff = null;

    /**
     * The timestamp indicating when the job should timeout.
     */
    public DateTimeInterface|int|null $retryUntil = null;

    /**
     * The retry window in seconds when the deadline comes from the listener's RetryFor attribute.
     *
     * Unlike Laravel, the window is kept so queue:retry can refresh the deadline.
     */
    public ?int $retryFor = null;

    /**
     * The number of seconds the job can run before timing out.
     */
    public ?int $timeout = null;

    /**
     * Indicates if the job should fail if the timeout is exceeded.
     */
    public bool $failOnTimeout = false;

    /**
     * Indicates if worker crashes should count towards the maximum exceptions.
     */
    public bool $countCrashesAsExceptions = false;

    /**
     * Indicates if the job should be encrypted.
     */
    public bool $shouldBeEncrypted = false;

    /**
     * Indicates if the job should be deleted when models are missing.
     */
    public ?bool $deleteWhenMissingModels = null;

    /**
     * Indicates if the listener should be unique.
     */
    public bool $shouldBeUnique = false;

    /**
     * Indicates if the listener should be unique until processing begins.
     */
    public bool $shouldBeUniqueUntilProcessing = false;

    /**
     * The unique ID of the listener.
     */
    public mixed $uniqueId = null;

    /**
     * The number of seconds the unique lock should be maintained.
     */
    public ?int $uniqueFor = null;

    /**
     * The debounce ID of the listener.
     */
    public mixed $debounceId = null;

    /**
     * Create a new job instance.
     *
     * @param class-string $class
     * @param array<array-key, mixed> $data
     */
    public function __construct(string $class, string $method, array $data)
    {
        $this->data = $data;
        $this->class = $class;
        $this->method = $method;
    }

    /**
     * Handle the queued job.
     */
    public function handle(Container $container): void
    {
        $handler = $this->setJobInstanceIfNecessary(
            $this->job,
            $container->make($this->class)
        );

        $handler->{$this->method}(...array_values($this->data));
    }

    /**
     * Determine if the listener should be unique.
     */
    public function shouldBeUnique(): bool
    {
        return $this->shouldBeUnique;
    }

    /**
     * Determine if the listener should be unique until processing begins.
     */
    public function shouldBeUniqueUntilProcessing(): bool
    {
        return $this->shouldBeUniqueUntilProcessing;
    }

    /**
     * Get the unique ID for the listener.
     */
    public function uniqueId(): mixed
    {
        return $this->uniqueId;
    }

    /**
     * Get the number of seconds the unique lock should be maintained.
     */
    public function uniqueFor(): ?int
    {
        return $this->uniqueFor;
    }

    /**
     * Get the cache store used to manage unique locks.
     */
    public function uniqueVia(): ?Cache
    {
        $listener = Container::getInstance()->make($this->class);

        if (! method_exists($listener, 'uniqueVia')) {
            return null;
        }

        return $listener->uniqueVia(...array_values($this->data));
    }

    /**
     * Get the debounce ID for the listener.
     */
    public function debounceId(): mixed
    {
        return $this->debounceId;
    }

    /**
     * Get the cache store used to manage debounce ownership.
     */
    public function debounceVia(): ?Cache
    {
        $listener = Container::getInstance()->make($this->class);

        if (! method_exists($listener, 'debounceVia')) {
            return null;
        }

        return $listener->debounceVia(...array_values($this->data));
    }

    /**
     * Set the job instance of the given class if necessary.
     */
    protected function setJobInstanceIfNecessary(Job $job, object $instance): object
    {
        if (isset(class_uses_recursive($instance)[InteractsWithQueue::class])) {
            // Container resolution may return a worker-shared listener. Clone the
            // configured instance before injecting the job owned by this execution.
            $instance = clone $instance;
            $instance->setJob($job);
        }

        return $instance;
    }

    /**
     * Call the failed method on the job instance.
     *
     * The event instance and the exception will be passed.
     */
    public function failed(?Throwable $e): void
    {
        $handler = Container::getInstance()->make($this->class);

        $parameters = array_merge(array_values($this->data), [$e]);

        if (method_exists($handler, 'failed')) {
            $handler->failed(...$parameters);
        }
    }

    // Current queue producers always pass arrays. Legacy serialized-string
    // listener payloads are intentionally unsupported in Hypervel 0.4.

    /**
     * Get the display name for the queued job.
     */
    public function displayName(): string
    {
        return $this->class;
    }

    /**
     * Prepare the instance for cloning.
     */
    public function __clone(): void
    {
        $this->data = array_map(function ($data) {
            return is_object($data) && ! $data instanceof UnitEnum ? clone $data : $data;
        }, $this->data);
    }
}
