<?php

declare(strict_types=1);

namespace Hypervel\Queue;

use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Traits\ReadsClassAttributes;
use UnitEnum;

use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function class_implements;
use function class_parents;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_null;
use function is_string;

class QueueRoutes
{
    use ReadsClassAttributes;

    /**
     * The mapping of class names to their default routes.
     *
     * @var array<class-string, array{null|string, null|string}|string>
     */
    protected array $routes = [];

    /**
     * The queues that have been forwarded to another queue and/or connection.
     *
     * @var array<array-key, array{null|string, null|string}>
     */
    protected array $forwards = [];

    /**
     * Resolve the connection configured directly on a queueable or through queue routes.
     */
    public function resolveConnection(object $queueable): ?string
    {
        $connection = $this->getAttributeValue($queueable, Connection::class, 'connection')
            ?? $this->getConnection($queueable);

        return $connection instanceof UnitEnum ? (string) enum_value($connection) : $connection;
    }

    /**
     * Get the queue connection that a given queueable instance should be routed to.
     *
     * @param null|string|UnitEnum $queue the caller-selected queue, overriding the queueable's queue when resolving a forwarded connection
     */
    public function getConnection(object $queueable, UnitEnum|string|null $queue = null): ?string
    {
        $route = $this->getRoute($queueable);

        if (is_array($route) && $route[0] !== null) {
            return $route[0];
        }

        if (empty($this->forwards)) {
            return null;
        }

        return $this->forwardedConnection(
            $queue ?? $this->getAttributeValue($queueable, QueueAttribute::class, 'queue')
                ?? (is_string($route) ? $route : ($route[1] ?? null))
        );
    }

    /**
     * Get the connection the given queue has been forwarded to.
     */
    protected function forwardedConnection(UnitEnum|string|null $queue): ?string
    {
        if (is_null($queue)) {
            return null;
        }

        return $this->forwards[enum_value($queue)][0] ?? null;
    }

    /**
     * Get the queue that a given queueable instance should be routed to.
     */
    public function getQueue(object $queueable): ?string
    {
        $route = $this->getRoute($queueable);

        if (is_null($route)) {
            return null;
        }

        return is_string($route)
            ? $route
            : $route[1];
    }

    /**
     * Get the queue the given queue has been forwarded to.
     */
    public function forwardedQueue(string $queue, ?string $connection = null): string
    {
        if (! isset($this->forwards[$queue])) {
            return $queue;
        }

        [$forwardConnection, $forwardQueue] = $this->forwards[$queue];

        return is_null($forwardConnection) || $forwardConnection === $connection
            ? $forwardQueue ?? $queue
            : $queue;
    }

    /**
     * Apply only forwards explicitly scoped to the given connection.
     */
    public function forwardedQueueForConnection(string $queue, ?string $connection): string
    {
        return isset($this->forwards[$queue][0])
            ? $this->forwardedQueue($queue, $connection)
            : $queue;
    }

    /**
     * @internal
     * @return list<string>
     */
    public function registeredConnections(): array
    {
        $connections = [];
        foreach ([$this->routes, $this->forwards] as $routes) {
            foreach ($routes as $route) {
                if (is_array($route) && $route[0] !== null && $route[0] !== '') {
                    $connections[] = $route[0];
                }
            }
        }

        return array_values(array_unique($connections));
    }

    /**
     * Get the route for a given queueable instance.
     *
     * @return null|array{null|string, null|string}|string
     */
    public function getRoute(object $queueable): array|string|null
    {
        return $this->routeForClass($queueable::class);
    }

    /**
     * @internal prepare a job's logical destination before the storage driver applies queue forwards
     * @param class-string $job
     * @return array{?string, string}
     */
    public function destinationFor(string $job, string $defaultQueue): array
    {
        $route = $this->routeForClass($job);
        $queue = is_string($route) ? $route : ($route[1] ?? $defaultQueue);
        $connection = is_array($route) ? $route[0] : null;

        return [$connection ?? $this->forwardedConnection($queue), $queue];
    }

    /**
     * @param class-string $queueable
     * @return null|array{null|string, null|string}|string
     */
    private function routeForClass(string $queueable): array|string|null
    {
        if (empty($this->routes)) {
            return null;
        }

        $classes = array_merge(
            [$queueable],
            class_parents($queueable) ?: [],
            class_implements($queueable) ?: [],
            class_uses_recursive($queueable)
        );

        foreach ($classes as $class) {
            if (isset($this->routes[$class])) {
                return $this->routes[$class];
            }
        }

        return null;
    }

    /**
     * Register the queue route for the given class.
     *
     * The route persists on the singleton registry for the worker lifetime
     * and affects every subsequent dispatch of that class.
     *
     * @param array<class-string, array{null|string|UnitEnum, null|string|UnitEnum}|string|UnitEnum>|class-string $class
     */
    #[BootOnly(whenShared: true)]
    public function set(array|string $class, UnitEnum|string|null $queue = null, UnitEnum|string|null $connection = null): void
    {
        $routes = is_array($class) ? $class : [$class => [$connection, $queue]];

        foreach ($routes as $from => $to) {
            $this->routes[$from] = is_array($to)
                ? array_map(
                    fn ($value) => $value instanceof UnitEnum ? (string) enum_value($value) : $value,
                    $to
                )
                : ($to instanceof UnitEnum ? (string) enum_value($to) : $to);
        }
    }

    /**
     * Register a forward for the given queue.
     *
     * Forwards persist on the singleton registry for the worker lifetime
     * and affect every subsequent dispatch and queue operation.
     *
     * @param array<array-key, null|string|UnitEnum>|string|UnitEnum $queue
     */
    #[BootOnly(whenShared: true)]
    public function forward(UnitEnum|array|string $queue, UnitEnum|string|null $to = null, UnitEnum|string|null $connection = null): void
    {
        $forwards = is_array($queue) ? $queue : [enum_value($queue) => $to];

        foreach ($forwards as $from => $destination) {
            $this->forwards[$from] = [
                $connection instanceof UnitEnum ? (string) enum_value($connection) : $connection,
                $destination instanceof UnitEnum ? (string) enum_value($destination) : $destination,
            ];
        }
    }

    /**
     * Get all registered queue routes.
     *
     * @return array<class-string, array{null|string, null|string}|string>
     */
    public function all(): array
    {
        return $this->routes;
    }
}
