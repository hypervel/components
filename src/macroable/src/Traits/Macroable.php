<?php

declare(strict_types=1);

namespace Hypervel\Support\Traits;

use BadMethodCallException;
use Closure;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use SensitiveParameter;
use Throwable;

use function sprintf;

trait Macroable
{
    /**
     * The registered string macros.
     *
     * @var array<string, callable>
     */
    protected static array $macros = [];

    /**
     * Register a custom macro.
     *
     * Macros persist in a static property for the worker lifetime and apply
     * to every subsequent call on the macroable class.
     */
    #[BootOnly]
    public static function macro(string $name, callable $macro): void
    {
        static::$macros[$name] = $macro;
    }

    /**
     * Mix another object into the class.
     *
     * Each public and protected method must return a callable. Keep helper
     * methods private so they aren't invoked during worker boot. Registered
     * macros affect all requests in the worker.
     *
     * @throws ReflectionException
     */
    #[BootOnly]
    public static function mixin(object $mixin, bool $replace = true): void
    {
        $methods = (new ReflectionClass($mixin))->getMethods(
            ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED
        );

        foreach ($methods as $method) {
            if ($replace || ! static::hasMacro($method->name)) {
                static::macro($method->name, $method->invoke($mixin));
            }
        }
    }

    /**
     * Check if macro is registered.
     */
    public static function hasMacro(string $name): bool
    {
        return isset(static::$macros[$name]);
    }

    /**
     * Flush the existing macros.
     *
     * Clears worker-wide macros; concurrent coroutines may resolve different
     * methods depending on timing.
     */
    #[BootOrTestsOnly]
    public static function flushMacros(): void
    {
        static::$macros = [];
    }

    /**
     * Dynamically handle calls to the class.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException if the macro does not exist
     * @throws Throwable if the macro throws
     */
    public static function __callStatic(string $method, #[SensitiveParameter] array $parameters): mixed
    {
        if (! static::hasMacro($method)) {
            throw new BadMethodCallException(sprintf(
                'Method %s::%s does not exist.',
                static::class,
                $method
            ));
        }

        $macro = static::$macros[$method];

        if ($macro instanceof Closure) {
            // PHP warns when a valid first-class callable cannot be rebound; retain the original callable.
            $macro = @$macro->bindTo(null, static::class) ?? $macro;
        }

        return $macro(...$parameters);
    }

    /**
     * Dynamically handle calls to the class.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException if the macro does not exist
     * @throws Throwable if the macro throws
     */
    public function __call(string $method, #[SensitiveParameter] array $parameters): mixed
    {
        if (! static::hasMacro($method)) {
            throw new BadMethodCallException(sprintf(
                'Method %s::%s does not exist.',
                static::class,
                $method
            ));
        }

        $macro = static::$macros[$method];

        if ($macro instanceof Closure) {
            // PHP warns when a valid callable cannot use a binding form; select the first form it accepts.
            $macro = @$macro->bindTo($this, static::class)
                ?? @$macro->bindTo(null, static::class)
                ?? $macro;
        }

        return $macro(...$parameters);
    }
}
