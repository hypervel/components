<?php

declare(strict_types=1);

namespace Hypervel\Di\Aop;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Support\SplPriorityQueue;
use SensitiveParameter;
use ValueError;

use function array_is_list;
use function array_merge;
use function array_reverse;
use function array_slice;
use function count;
use function is_int;
use function max;
use function min;

class ProxyDispatcher
{
    /**
     * Dispatch an intercepted method through its aspect chain.
     *
     * The original method receives the `keys` map and reads its parameters from it by name.
     *
     * @param class-string $className
     * @param array{keys?: array<string, mixed>, order?: list<string>, variadic?: string} $arguments
     * @param Closure(array<string, mixed>): mixed $originalMethod
     */
    public static function dispatch(
        string $className,
        string $methodName,
        #[SensitiveParameter]
        array $arguments,
        Closure $originalMethod,
        ?object $instance
    ): mixed {
        $proceedingJoinPoint = new ProceedingJoinPoint(
            $originalMethod,
            $className,
            $methodName,
            $arguments,
            $instance
        );
        // Leave the join point as the sole owner so passing the map by reference avoids a copy.
        unset($arguments);

        $chain = AspectManager::get($className, $methodName) ?? self::compile($className, $methodName);

        return $chain($proceedingJoinPoint);
    }

    /**
     * Invoke from a strict call site and unpack variadics from a variable to preserve references.
     *
     * @internal
     *
     * @param list<mixed> $fixed
     * @param array<array-key, mixed> $variadic
     */
    public static function invokeStrict(
        Closure $method,
        #[SensitiveParameter]
        array $fixed,
        #[SensitiveParameter]
        array &$variadic = []
    ): mixed {
        return $method(...$fixed, ...$variadic);
    }

    /**
     * Reconstruct the arguments visible to the intercepted method.
     *
     * @param array<int, mixed> $fixed
     * @param array<int, mixed> $variadic
     * @return list<mixed>
     */
    public static function resolveArguments(
        int $count,
        #[SensitiveParameter]
        array $fixed,
        #[SensitiveParameter]
        array $variadic = []
    ): array {
        $fixedCount = min($count, count($fixed));

        return array_merge(
            array_slice($fixed, 0, $fixedCount),
            array_slice($variadic, 0, max(0, $count - $fixedCount))
        );
    }

    /**
     * Resolve one argument visible to the intercepted method.
     *
     * @param array<int, mixed> $fixed
     * @param array<int, mixed> $variadic
     */
    public static function resolveArgument(
        int $count,
        #[SensitiveParameter]
        array $fixed,
        #[SensitiveParameter]
        array $variadic,
        int $position
    ): mixed {
        if ($position < 0) {
            throw new ValueError('func_get_arg(): Argument #1 ($position) must be greater than or equal to 0');
        }

        if ($position >= $count) {
            throw new ValueError(
                'func_get_arg(): Argument #1 ($position) must be less than the number of the arguments passed '
                . 'to the currently executed function'
            );
        }

        // Generated proxies supply lists. Preserve positional reindexing for
        // sparse inputs and the existing resolver for subclasses.
        if (static::class === self::class) {
            $fixedCount = count($fixed);
            if ($position < $fixedCount && array_is_list($fixed)) {
                return $fixed[$position];
            }

            $offset = $position - $fixedCount;
            if ($offset >= 0 && $offset < count($variadic) && array_is_list($variadic)) {
                return $variadic[$offset];
            }
        }

        return static::resolveArguments($count, $fixed, $variadic)[$position];
    }

    /**
     * Capture the positional variadic arguments visible to the original call.
     *
     * @param array<array-key, mixed> $arguments
     * @return list<mixed>
     */
    public static function captureVariadicArguments(
        #[SensitiveParameter]
        array &$arguments,
        int $limit,
        bool $byReference
    ): array {
        if ($limit === 0) {
            return [];
        }

        $captured = [];

        foreach ($arguments as $key => &$argument) {
            if (! is_int($key)) {
                continue;
            }

            if (count($captured) >= $limit) {
                break;
            }

            if ($byReference) {
                $captured[] = &$argument;
            } else {
                $captured[] = $argument;
            }
        }

        unset($argument);

        return $captured;
    }

    /**
     * Compile and cache the ordered aspect chain for a class method.
     *
     * @return Closure(ProceedingJoinPoint): mixed
     */
    private static function compile(string $className, string $methodName): Closure
    {
        $matchedAspects = [];

        foreach (AspectCollector::getClassRules() as $aspect => $rules) {
            foreach ($rules as $rule) {
                if (Aspect::isMatch($className, $methodName, $rule)) {
                    $matchedAspects[] = $aspect;
                    break;
                }
            }
        }

        $queue = new SplPriorityQueue;

        foreach ($matchedAspects as $aspect) {
            $queue->insert($aspect, AspectCollector::getPriority($aspect));
        }

        $resolvedAspects = [];

        while ($queue->valid()) {
            $resolvedAspects[] = $queue->current();
            $queue->next();
        }

        // Mirrors ProceedingJoinPoint::processOriginalMethod() without the extra call.
        $chain = static function (ProceedingJoinPoint $point): mixed {
            $point->pipe = null;

            return ($point->originalMethod)($point->arguments['keys']);
        };

        foreach (array_reverse($resolvedAspects) as $aspect) {
            $next = $chain;
            $chain = static function (ProceedingJoinPoint $point) use ($aspect, $next): mixed {
                $point->pipe = $next;

                return Container::getInstance()->make($aspect)->process($point);
            };
        }

        // Publish only the complete immutable chain so another coroutine can never
        // observe a cache entry while it is still being assembled.
        AspectManager::set($className, $methodName, $chain);

        return $chain;
    }
}
