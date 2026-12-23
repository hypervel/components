<?php

declare(strict_types=1);

namespace Hypervel\Di\Aop;

use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\SplPriorityQueue;
use InvalidArgumentException;
use PhpParser\NodeVisitor;

use function in_array;
use function method_exists;

/**
 * Registry of AST visitors used during proxy class generation.
 *
 * @mixin SplPriorityQueue<class-string<NodeVisitor>, int>
 */
class AstVisitorRegistry
{
    /**
     * @var null|SplPriorityQueue<class-string<NodeVisitor>, int>
     */
    protected static ?SplPriorityQueue $queue = null;

    /**
     * @var array<int, class-string<NodeVisitor>>
     */
    protected static array $values = [];

    /**
     * Delegate unknown static calls to the underlying priority queue.
     *
     * @param array<array-key, mixed> $arguments
     */
    public static function __callStatic(string $name, array $arguments): mixed
    {
        $queue = static::getQueue();
        if (method_exists($queue, $name)) {
            return $queue->{$name}(...$arguments);
        }
        throw new InvalidArgumentException('Invalid method for ' . __CLASS__);
    }

    /**
     * Insert a visitor class name with optional priority.
     *
     * Visitor registrations persist in a static queue for the worker lifetime
     * and are used by proxy generation.
     *
     * @param class-string<NodeVisitor> $value
     */
    #[BootOnly]
    public static function insert(string $value, int $priority = 0): bool
    {
        static::$values[] = $value;
        return static::getQueue()->insert($value, $priority);
    }

    /**
     * Determine if a visitor class has been registered.
     */
    public static function exists(string $value): bool
    {
        return in_array($value, static::$values, true);
    }

    /**
     * Get the priority queue of registered visitors.
     *
     * @return SplPriorityQueue<class-string<NodeVisitor>, int>
     */
    public static function getQueue(): SplPriorityQueue
    {
        if (! static::$queue instanceof SplPriorityQueue) {
            static::$queue = new SplPriorityQueue;
        }
        return static::$queue;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$queue = null;
        static::$values = [];
    }
}
