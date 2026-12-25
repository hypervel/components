<?php

declare(strict_types=1);

use Hypervel\Support\ClassMetadataCache;
use Hypervel\Support\Traits\ReflectsClosures;

if (! function_exists('lazy')) {
    /**
     * Create a lazy instance.
     *
     * @template TValue of object
     *
     * @param class-string<TValue>|(Closure(TValue): mixed) $class
     * @param (Closure(TValue): mixed)|int $callback
     * @param array<string, mixed> $eager
     * @return TValue
     *
     * @throws ReflectionException
     */
    function lazy(string|Closure $class, Closure|int $callback = 0, int $options = 0, array $eager = []): object
    {
        static $closureReflector;

        $closureReflector ??= new class {
            use ReflectsClosures;

            public function typeFromParameter(Closure $callback): string
            {
                return $this->firstClosureParameterType($callback);
            }
        };

        /**
         * @var Closure(TValue): mixed $callback
         * @var int $options
         */
        [$class, $callback, $options] = is_string($class)
            ? [$class, $callback, $options]
            : [$closureReflector->typeFromParameter($class), $class, $callback ?: $options];

        /** @var ReflectionClass<TValue> $reflectionClass */
        $reflectionClass = ClassMetadataCache::reflectClass($class);

        $instance = $reflectionClass->newLazyGhost(function ($instance) use ($callback) {
            $result = $callback($instance);

            if (is_array($result)) {
                // @phpstan-ignore method.notFound (the class decides whether it has a constructor)
                $instance->__construct(...$result);
            }
        }, $options);

        foreach ($eager as $property => $value) {
            $reflectionClass->getProperty($property)->setRawValueWithoutLazyInitialization($instance, $value);
        }

        return $instance;
    }
}

if (! function_exists('proxy')) {
    /**
     * Create a lazy proxy instance.
     *
     * @template TValue of object
     *
     * @param class-string<TValue>|(Closure(TValue, array<string, mixed>): TValue) $class
     * @param (Closure(TValue, array<string, mixed>): TValue)|int $callback
     * @param array<string, mixed> $eager
     * @return TValue
     *
     * @throws ReflectionException
     */
    function proxy(string|Closure $class, Closure|int $callback = 0, int $options = 0, array $eager = []): object
    {
        static $closureReflector;

        $closureReflector ??= new class {
            use ReflectsClosures;

            public function get(Closure $callback): string
            {
                return $this->closureReturnTypes($callback)[0] ?? $this->firstClosureParameterType($callback);
            }
        };

        /**
         * @var Closure(TValue, array<string, mixed>): TValue $callback
         * @var int $options
         */
        [$class, $callback, $options] = is_string($class)
            ? [$class, $callback, $options]
            : [$closureReflector->get($class), $class, $callback ?: $options];

        /** @var ReflectionClass<TValue> $reflectionClass */
        $reflectionClass = ClassMetadataCache::reflectClass($class);

        $proxy = $reflectionClass->newLazyProxy(fn ($proxy) => $callback($proxy, $eager), $options);

        foreach ($eager as $property => $value) {
            $reflectionClass->getProperty($property)->setRawValueWithoutLazyInitialization($proxy, $value);
        }

        return $proxy;
    }
}
