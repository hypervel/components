<?php

declare(strict_types=1);

namespace Hypervel\Bus;

use Closure;
use Hypervel\Contracts\Bus\QueueingDispatcher;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Queue\Queue;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Foundation\Bus\PendingChain;
use Hypervel\Pipeline\Pipeline;
use Hypervel\Queue\Attributes\Delay;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Queue\InteractsWithQueue;
use Hypervel\Queue\Jobs\SyncJob;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Queue\Concerns\ResolvesQueueRoutes;
use Hypervel\Support\Traits\ReadsClassAttributes;
use RuntimeException;

use function array_key_exists;
use function array_merge;
use function call_user_func;
use function is_object;
use function method_exists;

class Dispatcher implements QueueingDispatcher
{
    use ReadsClassAttributes;
    use ResolvesQueueRoutes;

    /**
     * The pipeline instance for the bus.
     */
    protected Pipeline $pipeline;

    /**
     * The prepared pipeline for commands that handle themselves.
     */
    private ?Closure $commandPipeline = null;

    /**
     * The pipes to send commands through before dispatching.
     *
     * @var array<array-key, callable|object|string>
     */
    protected array $pipes = [];

    /**
     * The command to handler mapping for non-self-handling events.
     *
     * @var array<class-string, string>
     */
    protected array $handlers = [];

    /**
     * Indicate if dispatching after response is disabled.
     */
    protected bool $allowsDispatchingAfterResponses = true;

    /**
     * Create a new command dispatcher instance.
     */
    public function __construct(
        protected Container $container,
        protected ?Closure $queueResolver = null,
    ) {
        // Subclasses can configure the pipeline directly. The base dispatcher only needs it after pipeThrough().
        if (static::class !== self::class) {
            $this->pipeline = new Pipeline($container);
        }
    }

    /**
     * Dispatch a command to its appropriate handler.
     */
    public function dispatch(mixed $command): mixed
    {
        return $this->queueResolver && $this->commandShouldBeQueued($command)
            ? $this->dispatchToQueue($command)
            : $this->dispatchNow($command);
    }

    /**
     * Dispatch a command to its appropriate handler in the current process.
     *
     * Queueable jobs will be dispatched to the "sync" queue.
     */
    public function dispatchSync(mixed $command, mixed $handler = null): mixed
    {
        if ($this->queueResolver
            && $this->commandShouldBeQueued($command)
            && method_exists($command, 'onConnection')
        ) {
            return $this->dispatchToQueue($command->onConnection('sync'));
        }

        return $this->dispatchNow($command, $handler);
    }

    /**
     * Dispatch a command to its appropriate handler in the current process without using the synchronous queue.
     */
    public function dispatchNow(mixed $command, mixed $handler = null): mixed
    {
        $uses = class_uses_recursive($command);

        if (isset($uses[InteractsWithQueue::class], $uses[Queueable::class]) && ! $command->job) {
            // This synthetic job was never queued, so "sync" only labels its inline execution.
            $command->setJob(new SyncJob($this->container, '[]', 'sync', 'sync'));
        }

        $handler = $handler ?: $this->getCommandHandler($command);

        if (static::class === self::class) {
            if ($this->pipes === []) {
                return $handler
                    ? self::invokeHandler($handler, $command)
                    : self::invokeCommand($this->container, $command);
            }

            if (! $handler) {
                $container = $this->container;
                // The dispatcher outlives the request. Pass each command into the cached pipeline so it cannot retain the last one.
                $pipeline = $this->commandPipeline ??= $this->pipeline->toClosure(
                    static fn (mixed $command): mixed => self::invokeCommand($container, $command)
                );

                return $pipeline($command);
            }
        }

        $callback = $handler
            ? static fn (mixed $command): mixed => self::invokeHandler($handler, $command)
            : fn (mixed $command): mixed => self::invokeCommand($this->container, $command);

        if ($this->pipeline::class !== Pipeline::class) {
            return $this->pipeline->send($command)->through($this->pipes)->then($callback);
        }

        return $this->pipeline->through($this->pipes)->toClosure($callback)($command);
    }

    /**
     * Dispatch the command to its resolved handler.
     */
    private static function invokeHandler(object $handler, mixed $command): mixed
    {
        $method = method_exists($handler, 'handle') ? 'handle' : '__invoke';

        // @phpstan-ignore method.notFound (the handler defines the method chosen by name above)
        return $handler->{$method}($command);
    }

    /**
     * Invoke a self-handling command with its dependencies.
     */
    private static function invokeCommand(Container $container, mixed $command): mixed
    {
        $method = method_exists($command, 'handle') ? 'handle' : '__invoke';

        // @phpstan-ignore argument.type (a command and its handle or __invoke method form a callable)
        return $container->call([$command, $method]);
    }

    /**
     * Dispatch multiple commands in bulk to their appropriate handlers on the queue.
     */
    public function bulk(iterable $jobs): void
    {
        $queueResolver = $this->queueResolver;

        if ($queueResolver === null) {
            foreach ($jobs as $job) {
                $this->dispatchNow($job);
            }

            return;
        }

        $groups = [];

        foreach ($jobs as $job) {
            if (! $this->commandShouldBeQueued($job)) {
                $this->dispatchNow($job);

                continue;
            }

            $connection = $this->queueRoutes()->resolveConnection($job);

            $queue = $this->getAttributeValue($job, QueueAttribute::class, 'queue')
                ?? $this->resolveQueueFromQueueRoute($job)
                ?? null;

            // Connection and queue names may contain the same delimiter, so keep the route dimensions separate.
            $connectionKey = $connection ?? '';
            $queueKey = $queue ?? '';

            $groups[$connectionKey][$queueKey]['connection'] = $connection;
            $groups[$connectionKey][$queueKey]['queue'] = $queue;
            $groups[$connectionKey][$queueKey]['jobs'][] = $job;
        }

        foreach ($groups as $connectionGroups) {
            foreach ($connectionGroups as $group) {
                $queueResolver($group['connection'])->bulk(
                    $group['jobs'],
                    '',
                    $group['queue']
                );
            }
        }
    }

    /**
     * Attempt to find the batch with the given ID.
     */
    public function findBatch(string $batchId): ?Batch
    {
        return $this->container->make(BatchRepository::class)->find($batchId);
    }

    /**
     * Create a new batch of queueable jobs.
     */
    public function batch(mixed $jobs): PendingBatch
    {
        return new PendingBatch($this->container, Collection::wrap($jobs));
    }

    /**
     * Create a new chain of queueable jobs.
     */
    public function chain(mixed $jobs = null): PendingChain
    {
        $jobs = Collection::wrap($jobs);
        $jobs = ChainedBatch::prepareNestedBatches($jobs);

        return new PendingChain($jobs->shift(), $jobs->toArray());
    }

    /**
     * Determine if the given command has a handler.
     */
    public function hasCommandHandler(mixed $command): bool
    {
        return array_key_exists($command::class, $this->handlers);
    }

    /**
     * Retrieve the handler for a command.
     */
    public function getCommandHandler(mixed $command): mixed
    {
        if ($this->hasCommandHandler($command)) {
            return $this->container->make($this->handlers[$command::class]);
        }

        return false;
    }

    /**
     * Determine if the given command should be queued.
     *
     * @phpstan-assert-if-true =object $command
     */
    protected function commandShouldBeQueued(mixed $command): bool
    {
        return $command instanceof ShouldQueue;
    }

    /**
     * Dispatch a command to its appropriate handler behind a queue.
     *
     * @throws RuntimeException
     */
    public function dispatchToQueue(object $command): mixed
    {
        $connection = $this->queueRoutes()->resolveConnection($command);

        // @phpstan-ignore argument.type (the bus service provider sets the queue resolver)
        $queue = call_user_func($this->queueResolver, $connection);

        if (! $queue instanceof Queue) {
            throw new RuntimeException('Queue resolver did not return a Queue implementation.');
        }

        if (method_exists($command, 'queue')) {
            return $command->queue($queue, $command);
        }

        return $this->pushCommandToQueue($queue, $command);
    }

    /**
     * Push the command onto the given queue instance.
     */
    protected function pushCommandToQueue(Queue $queue, object $command): mixed
    {
        $queueName = $this->getAttributeValue($command, QueueAttribute::class, 'queue')
            ?? $this->resolveQueueFromQueueRoute($command)
            ?? null;

        $delay = $this->getAttributeValue($command, Delay::class, 'delay');

        if (isset($delay)) {
            return $queue->later($delay, $command, queue: $queueName);
        }

        return $queue->push($command, queue: $queueName);
    }

    /**
     * Dispatch a command to its appropriate handler after the current process.
     */
    public function dispatchAfterResponse(mixed $command, mixed $handler = null): void
    {
        if (! $this->allowsDispatchingAfterResponses) {
            rescue(fn () => $this->dispatchSync($command, $handler), report: true);

            return;
        }

        // Coroutine::defer already reports uncaught exceptions without rendering a response.
        Coroutine::defer(function () use ($command, $handler): void {
            if (is_object($command)) {
                DispatchLockContext::claim($command);
            }

            try {
                $this->dispatchSync($command, $handler);
            } finally {
                if (is_object($command)) {
                    DispatchLockContext::release($command);
                }
            }
        });

        if (is_object($command)) {
            DispatchLockContext::delegate($command);
        }
    }

    /**
     * Get the container that owns the queue routes.
     */
    protected function queueRoutesContainer(): Container
    {
        return $this->container;
    }

    /**
     * Set the pipes through which commands should be piped before dispatching.
     *
     * The pipes persist on the singleton dispatcher for the worker lifetime
     * and apply to every subsequent dispatch; per-request use races across
     * coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function pipeThrough(array $pipes): static
    {
        $this->pipes = $pipes;

        if (static::class === self::class) {
            $this->pipeline = (new Pipeline($this->container))->through($pipes);
            $this->commandPipeline = null;
        }

        return $this;
    }

    /**
     * Map a command to a handler.
     *
     * The handler map persists on the singleton dispatcher for the worker
     * lifetime; per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function map(array $map): static
    {
        $this->handlers = array_merge($this->handlers, $map);

        return $this;
    }

    /**
     * Allow dispatching after responses.
     *
     * Toggles a flag on the singleton dispatcher for the worker lifetime;
     * per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function withDispatchingAfterResponses(): static
    {
        $this->allowsDispatchingAfterResponses = true;

        return $this;
    }

    /**
     * Disable dispatching after responses.
     *
     * Toggles a flag on the singleton dispatcher for the worker lifetime;
     * per-request use races across coroutines.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function withoutDispatchingAfterResponses(): static
    {
        $this->allowsDispatchingAfterResponses = false;

        return $this;
    }
}
