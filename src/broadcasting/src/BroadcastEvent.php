<?php

declare(strict_types=1);

namespace Hypervel\Broadcasting;

use DateTimeInterface;
use Hypervel\Bus\Queueable;
use Hypervel\Contracts\Broadcasting\Factory as BroadcastingFactory;
use Hypervel\Contracts\Broadcasting\ShouldBroadcast;
use Hypervel\Contracts\Broadcasting\ShouldRescue;
use Hypervel\Contracts\Queue\ShouldBeEncrypted;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Contracts\Queue\ShouldQueueViaOutbox;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Queue\Attributes\Backoff;
use Hypervel\Queue\Attributes\CountCrashesAsExceptions;
use Hypervel\Queue\Attributes\DeleteWhenMissingModels;
use Hypervel\Queue\Attributes\FailOnTimeout;
use Hypervel\Queue\Attributes\MaxExceptions;
use Hypervel\Queue\Attributes\ReadsQueueAttributes;
use Hypervel\Queue\Attributes\Timeout;
use Hypervel\Queue\Attributes\Tries;
use Hypervel\Support\Arr;
use Hypervel\Support\ClassMetadataCache;
use Throwable;
use UnitEnum;

use function array_merge;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_null;
use function method_exists;
use function property_exists;

class BroadcastEvent implements ShouldQueue
{
    use Queueable;
    use ReadsQueueAttributes;

    /**
     * The event instance.
     *
     * @var ShouldBroadcast
     */
    public mixed $event;

    /**
     * The number of times the job may be attempted.
     */
    public ?int $tries;

    /**
     * The number of seconds the job can run before timing out.
     */
    public ?int $timeout;

    /**
     * The number of seconds to wait before retrying the job when encountering an uncaught exception.
     *
     * @var null|array<int, int>|int
     */
    public array|int|null $backoff;

    /**
     * The maximum number of unhandled exceptions to allow before failing.
     */
    public ?int $maxExceptions;

    public readonly bool $shouldBeEncrypted;

    public readonly bool $failOnTimeout;

    public readonly bool $countCrashesAsExceptions;

    /**
     * Delete the job if its models no longer exist.
     */
    public bool $deleteWhenMissingModels = true;

    /**
     * Create a new job handler instance.
     *
     * @param ShouldBroadcast $event
     */
    public function __construct(mixed $event)
    {
        $this->event = $event;
        $this->shouldBeEncrypted = $event instanceof ShouldBeEncrypted;
        $this->failOnTimeout = $this->getAttributeValue($event, FailOnTimeout::class, 'failOnTimeout', false);
        $this->countCrashesAsExceptions = $this->getAttributeValue($event, CountCrashesAsExceptions::class, 'countCrashesAsExceptions', false);
        $this->tries = $this->getAttributeValue($event, Tries::class, 'tries');
        $this->timeout = $this->getAttributeValue($event, Timeout::class, 'timeout');
        $this->backoff = $this->getAttributeValue($event, Backoff::class, 'backoff');
        $this->afterCommit = property_exists($event, 'afterCommit') ? ($event->afterCommit ?? null) : null;

        if (isset($event->viaOutbox)) {
            $this->viaOutbox = $event->viaOutbox;
        } elseif ($event instanceof ShouldQueueViaOutbox) {
            $this->viaOutbox = true;
        }

        if (isset($event->outboxDatabase)) {
            $this->outboxDatabase = $event->outboxDatabase;
        }

        $this->maxExceptions = $this->getAttributeValue($event, MaxExceptions::class, 'maxExceptions');
        $this->deleteWhenMissingModels = $this->getAttributeValue($event, DeleteWhenMissingModels::class, 'deleteWhenMissingModels', $this->deleteWhenMissingModels);
    }

    /**
     * Handle the queued job.
     */
    public function handle(BroadcastingFactory $manager): void
    {
        $name = method_exists($this->event, 'broadcastAs')
            ? (string) enum_value($this->event->broadcastAs())
            : $this->event::class;

        $channels = Arr::wrap($this->event->broadcastOn());

        if (empty($channels)) {
            return;
        }

        $connections = method_exists($this->event, 'broadcastConnections')
            ? $this->event->broadcastConnections()
            : [null];

        $payload = $this->getPayloadFromEvent($this->event);

        foreach ($connections as $connection) {
            $manager->connection($connection)->broadcast(
                $this->getConnectionChannels($channels, $connection),
                $name,
                $this->getConnectionPayload($payload, $connection)
            );
        }
    }

    /**
     * Get the payload for the given event.
     *
     * @param object $event
     * @return array<array-key, mixed>
     */
    protected function getPayloadFromEvent(mixed $event): array
    {
        if (method_exists($event, 'broadcastWith')
            && ! is_null($payload = $event->broadcastWith())
        ) {
            return array_merge($payload, ['socket' => data_get($event, 'socket')]);
        }

        $payload = [];

        foreach (ClassMetadataCache::properties($event) as $property) {
            if (! $property->isPublic() || ! $property->isInitialized($event)) {
                continue;
            }

            $payload[$property->name] = $this->formatProperty($property->getValue($event));
        }

        unset($payload['broadcastQueue']);

        return $payload;
    }

    /**
     * Format the given value for a property.
     */
    protected function formatProperty(mixed $value): mixed
    {
        if ($value instanceof Arrayable) {
            return $value->toArray();
        }

        return $value;
    }

    /**
     * Get the channels for the given connection.
     *
     * @param array<array-key, array<array-key, Channel|string>>|array<array-key, Channel|string> $channels
     * @return array<array-key, Channel|string>
     */
    protected function getConnectionChannels(array $channels, ?string $connection): array
    {
        // @phpstan-ignore return.type (channels keyed by connection have an entry for each connection)
        return is_array($channels[$connection ?? ''] ?? null)
            ? $channels[$connection ?? '']
            : $channels;
    }

    /**
     * Get the payload for the given connection.
     *
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>
     */
    protected function getConnectionPayload(array $payload, ?string $connection): array
    {
        $connectionPayload = is_array($payload[$connection ?? ''] ?? null)
            ? $payload[$connection ?? '']
            : $payload;

        if (isset($payload['socket'])) {
            $connectionPayload['socket'] = $payload['socket'];
        }

        return $connectionPayload;
    }

    /**
     * Get the middleware for the underlying event.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        if (! method_exists($this->event, 'middleware')) {
            return [];
        }

        return $this->event->middleware();
    }

    public function retryUntil(): DateTimeInterface|int|null
    {
        return method_exists($this->event, 'retryUntil')
            ? $this->event->retryUntil()
            : $this->retryForDeadline($this->event);
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $e = null): void
    {
        if (! method_exists($this->event, 'failed')) {
            return;
        }

        $this->event->failed($e);
    }

    /**
     * Handle a deferred dispatch or transaction cleanup failure.
     *
     * @internal
     */
    public function deferredDispatchFailed(Throwable $exception): void
    {
        if (! $this->event instanceof ShouldRescue) {
            throw $exception;
        }

        // The manager's rescue callback has returned before deferred queue work runs.
        rescue(static fn () => throw $exception);
    }

    /**
     * Get the display name for the queued job.
     */
    public function displayName(): string
    {
        return $this->event::class;
    }

    /**
     * Prepare the instance for cloning.
     */
    public function __clone(): void
    {
        $this->event = $this->event instanceof UnitEnum
            ? $this->event
            : clone $this->event;
    }
}
