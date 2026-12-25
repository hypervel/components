<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Hypervel\Contracts\Support\DeferringDisplayableValue;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Arr;
use Hypervel\Support\EncodedHtmlString;
use Hypervel\Support\Env;
use Hypervel\Support\Fluent;
use Hypervel\Support\HigherOrderTapProxy;
use Hypervel\Support\HtmlEncoderMarker;
use Hypervel\Support\Once;
use Hypervel\Support\Onceable;
use Hypervel\Support\Optional;
use Hypervel\Support\Sleep;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable as SupportStringable;

if (! function_exists('append_config')) {
    /**
     * Assign high numeric IDs to a config item to force appending.
     *
     * @param array<array-key, mixed> $array
     * @return array<array-key, mixed>
     */
    function append_config(array $array): array
    {
        $start = 9999;

        foreach ($array as $key => $value) {
            if (is_numeric($key)) {
                ++$start;

                $array[$start] = Arr::pull($array, $key);
            }
        }

        return $array;
    }
}

if (! function_exists('blank')) {
    /**
     * Determine if the given value is "blank".
     *
     * @phpstan-assert-if-false !=null|'' $value
     *
     * @phpstan-assert-if-true !=numeric|bool $value
     */
    function blank(mixed $value): bool
    {
        if (is_null($value)) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        if (is_numeric($value) || is_bool($value)) {
            return false;
        }

        if ($value instanceof Model) {
            return false;
        }

        if ($value instanceof Countable) {
            return count($value) === 0;
        }

        if ($value instanceof Stringable) {
            return trim((string) $value) === '';
        }

        return empty($value);
    }
}

if (! function_exists('class_basename')) {
    /**
     * Get the class "basename" of the given object / class.
     */
    function class_basename(object|string|int $class): string
    {
        $class = is_object($class) ? $class::class : $class;

        return basename(str_replace('\\', '/', (string) $class));
    }
}

if (! function_exists('class_uses_recursive')) {
    /**
     * Returns all traits used by a class, its parent classes and trait of their traits.
     *
     * @return array<trait-string, trait-string>
     */
    function class_uses_recursive(object|string $class): array
    {
        // A class never changes its traits, so a worker works them out once per class.
        static $resolved = [];

        if (is_object($class)) {
            $class = $class::class;
        }

        if (isset($resolved[$class])) {
            return $resolved[$class];
        }

        $name = null;

        // Another spelling of the name, or an alias, finds the result stored under the declared name.
        // The class is loaded here, as class_parents() would load it below.
        if (class_exists($class) || trait_exists($class)) {
            $name = (new ReflectionClass($class))->name;

            if (isset($resolved[$name])) {
                return $resolved[$name];
            }
        }

        $results = [];

        foreach (array_reverse(class_parents($class) ?: []) + [$class => $class] as $class) {
            $results += trait_uses_recursive($class);
        }

        $results = array_unique($results);

        // Stored under the declared name only, so the table is bounded by the loaded classes
        // however a caller spells the name.
        if ($name !== null) {
            $resolved[$name] = $results;
        }

        return $results;
    }
}

if (! function_exists('e')) {
    /**
     * Encode HTML special characters in a string.
     */
    function e(\BackedEnum|DeferringDisplayableValue|\Stringable|float|Htmlable|int|string|null $value, bool $doubleEncode = true): string
    {
        if ($value instanceof DeferringDisplayableValue) {
            $value = $value->resolveDisplayableValue();
        }

        if ($value instanceof Htmlable) {
            return $value->toHtml();
        }

        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        // Skip the encoder lookup on Blade's hot path while no encoder exists.
        if (HtmlEncoderMarker::$live === 0) {
            if (is_int($value)) {
                return (string) $value;
            }

            return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $doubleEncode);
        }

        return EncodedHtmlString::encode($value ?? '', $doubleEncode);
    }
}

if (! function_exists('env')) {
    /**
     * Get the value of an environment variable.
     *
     * @template TDefault
     *
     * @param (Closure(): TDefault)|TDefault $default
     * @return null|bool|string|TDefault
     */
    function env(string $key, mixed $default = null): mixed
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (env() is the helper for Env::get())
        return Env::get($key, $default);
    }
}

if (! function_exists('env_array')) {
    /**
     * Get a comma-separated environment variable as an array.
     *
     * @param array<int, string> $default
     * @return array<int, string>
     */
    function env_array(string $key, array $default = []): array
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (env_array() is the helper for Env::getArray())
        return Env::getArray($key, $default);
    }
}

if (! function_exists('env_or_fail')) {
    /**
     * Get a required environment variable.
     *
     * Evaluated at config-load time; a missing value aborts boot.
     */
    function env_or_fail(string $key): mixed
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (env_or_fail() is the helper for Env::getOrFail())
        return Env::getOrFail($key);
    }
}

if (! function_exists('filled')) {
    /**
     * Determine if a value is "filled".
     *
     * @phpstan-assert-if-true !=null|'' $value
     *
     * @phpstan-assert-if-false !=numeric|bool $value
     */
    function filled(mixed $value): bool
    {
        return ! blank($value);
    }
}

if (! function_exists('fluent')) {
    /**
     * Create a Fluent object from the given value.
     *
     * @template TKey of array-key = array-key
     * @template TValue = mixed
     *
     * @param null|array<TKey, TValue>|object $value
     * @return Fluent<TKey, TValue>
     */
    function fluent(array|object|null $value = null): Fluent
    {
        return new Fluent($value ?? []);
    }
}

if (! function_exists('literal')) {
    /**
     * Return a new literal or anonymous object using named arguments.
     */
    function literal(mixed ...$arguments): mixed
    {
        if (count($arguments) === 1 && array_is_list($arguments)) {
            return $arguments[0];
        }

        return (object) $arguments;
    }
}

if (! function_exists('object_get')) {
    /**
     * Get an item from an object using "dot" notation.
     *
     * @template TValue of object
     *
     * @param TValue $object
     * @return ($key is null|''|false ? TValue : mixed)
     */
    function object_get(object $object, bool|int|string|null $key, mixed $default = null): mixed
    {
        $key = (string) $key;

        if (trim($key) === '') {
            return $object;
        }

        foreach (explode('.', $key) as $segment) {
            if (! is_object($object) || ! isset($object->{$segment})) {
                return value($default);
            }

            $object = $object->{$segment};
        }

        return $object;
    }
}

if (! function_exists('once')) {
    /**
     * Ensures a callable is only called once, and returns the result on subsequent calls.
     *
     * @template  TReturnType
     *
     * @param callable(): TReturnType $callback
     * @return TReturnType
     */
    function once(callable $callback): mixed
    {
        $onceable = Onceable::tryFromTrace(
            debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 2),
            $callback,
        );

        return $onceable ? Once::instance()->value($onceable) : call_user_func($callback);
    }
}

if (! function_exists('optional')) {
    /**
     * Provide access to optional objects.
     *
     * @template TValue
     * @template TReturn
     *
     * @param TValue $value
     * @param null|(callable((TValue is null ? never : TValue)): TReturn) $callback
     * @return ($callback is null ? Optional<TValue> : ($value is null ? null : TReturn))
     */
    function optional(mixed $value = null, ?callable $callback = null): mixed
    {
        if (is_null($callback)) {
            return new Optional($value);
        }

        if (! is_null($value)) {
            return $callback($value);
        }

        return null;
    }
}

if (! function_exists('preg_replace_array')) {
    /**
     * Replace a given pattern with each value in the array sequentially.
     *
     * @param array<array-key, null|scalar|Stringable> $replacements
     */
    function preg_replace_array(string $pattern, array $replacements, string $subject): string
    {
        // Shifting the array on each match repeatedly renumbers all remaining values.
        $replacements = array_values($replacements);
        $index = 0;

        return preg_replace_callback($pattern, static function () use ($replacements, &$index): string {
            return (string) ($replacements[$index++] ?? '');
        }, $subject) ?? throw new RuntimeException(preg_last_error_msg());
    }
}

if (! function_exists('retry')) {
    /**
     * Retry an operation a given number of times.
     *
     * @template TValue
     *
     * @param int|list<float|int> $times
     * @param callable(int): TValue $callback
     * @param CarbonInterval|(Closure(int, Throwable): (CarbonInterval|float|int))|float|int $sleepMilliseconds
     * @param null|(callable(Throwable): bool) $when
     * @return TValue
     *
     * @throws Throwable
     */
    function retry(array|int $times, callable $callback, CarbonInterval|Closure|float|int $sleepMilliseconds = 0, ?callable $when = null): mixed
    {
        $attempts = 0;

        $backoff = [];

        if (is_array($times)) {
            $backoff = $times;

            $times = count($times) + 1;
        }

        while (true) {
            ++$attempts;
            --$times;

            try {
                return $callback($attempts);
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                if ($times < 1 || ($when && ! $when($e))) {
                    throw $e;
                }

                $sleepMilliseconds = $backoff[$attempts - 1] ?? $sleepMilliseconds;

                if ($sleepMilliseconds) {
                    $duration = $sleepMilliseconds instanceof Closure
                        ? $sleepMilliseconds($attempts, $e)
                        : $sleepMilliseconds;
                    $microseconds = (int) ($duration instanceof CarbonInterval
                        ? $duration->totalMicroseconds
                        : $duration * 1000);

                    if ($microseconds > 0) {
                        ConnectionResolver::releaseIdleConnections();
                    }

                    Sleep::usleep($microseconds);
                }
            }
        }
    }
}

if (! function_exists('str')) {
    /**
     * Get a new stringable object from the given string.
     *
     * @return ($string is null ? Stringable : SupportStringable)
     */
    function str(mixed $string = null): Stringable
    {
        if (func_num_args() === 0) {
            return new class {
                /**
                 * Dynamically pass method calls to the Str class.
                 *
                 * @param array<array-key, mixed> $parameters
                 */
                public function __call(string $method, array $parameters): mixed
                {
                    return Str::$method(...$parameters);
                }

                /**
                 * Get the string representation of the object.
                 */
                public function __toString(): string
                {
                    return '';
                }
            };
        }

        return new SupportStringable($string);
    }
}

if (! function_exists('tap')) {
    /**
     * Call the given Closure with the given value then return the value.
     *
     * @template TValue
     *
     * @param TValue $value
     * @param null|(callable(TValue): mixed) $callback
     * @return ($callback is null ? HigherOrderTapProxy<TValue> : TValue)
     */
    function tap(mixed $value, ?callable $callback = null): mixed
    {
        if (is_null($callback)) {
            return new HigherOrderTapProxy($value);
        }

        $callback($value);

        return $value;
    }
}

if (! function_exists('throw_if')) {
    /**
     * Throw the given exception if the given condition is true.
     *
     * @template TValue
     * @template TParams of mixed
     * @template TException of Throwable
     * @template TExceptionValue of TException|class-string<TException>|string
     *
     * @param TValue $condition
     * @param Closure(TParams): TExceptionValue|TExceptionValue $exception
     * @param TParams ...$parameters
     * @return TValue
     *
     * @phpstan-return ($condition is true ? never : ($condition is non-empty-mixed ? never : TValue))
     *
     * @throws TException
     */
    function throw_if(mixed $condition, Closure|Throwable|string $exception = 'RuntimeException', mixed ...$parameters): mixed
    {
        if ($condition) {
            if ($exception instanceof Closure) {
                $exception = $exception(...$parameters);
            }

            if (is_string($exception) && class_exists($exception) && is_a($exception, Throwable::class, true)) {
                $exception = new $exception(...$parameters);
            }

            throw is_string($exception) ? new RuntimeException($exception) : $exception;
        }

        return $condition;
    }
}

if (! function_exists('throw_unless')) {
    /**
     * Throw the given exception unless the given condition is true.
     *
     * @template TValue
     * @template TParams of mixed
     * @template TException of Throwable
     * @template TExceptionValue of TException|class-string<TException>|string
     *
     * @param TValue $condition
     * @param Closure(TParams): TExceptionValue|TExceptionValue $exception
     * @param TParams ...$parameters
     * @return TValue
     *
     * @phpstan-return ($condition is false ? never : ($condition is non-empty-mixed ? TValue : never))
     *
     * @throws TException
     */
    function throw_unless(mixed $condition, Closure|Throwable|string $exception = 'RuntimeException', mixed ...$parameters): mixed
    {
        throw_if(! $condition, $exception, ...$parameters);

        return $condition;
    }
}

if (! function_exists('trait_uses_recursive')) {
    /**
     * Returns all traits used by a trait and its traits.
     *
     * @return array<trait-string, trait-string>
     */
    function trait_uses_recursive(object|string $trait): array
    {
        $traits = class_uses($trait) ?: [];

        foreach ($traits as $trait) {
            $traits += trait_uses_recursive($trait);
        }

        // @phpstan-ignore return.type (each key of class_uses() is the same trait name as its value)
        return $traits;
    }
}

if (! function_exists('transform')) {
    /**
     * Transform the given value if it is present.
     *
     * @template TValue
     * @template TReturn
     * @template TDefault
     *
     * @param null|TValue $value
     * @param callable(TValue): TReturn $callback
     * @param callable(null|TValue): TDefault|TDefault $default
     * @return ($value is null|''|array{} ? TDefault : ($value is bool|Model|non-empty-array|numeric ? TReturn : ($value is Countable|string|Stringable ? TDefault|TReturn : TReturn)))
     */
    function transform(mixed $value, callable $callback, mixed $default = null): mixed
    {
        if (filled($value)) {
            return $callback($value);
        }

        if (is_callable($default)) {
            return $default($value);
        }

        return $default;
    }
}

if (! function_exists('windows_os')) {
    /**
     * Determine whether the current environment is Windows based.
     */
    function windows_os(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }
}

if (! function_exists('with')) {
    /**
     * Return the given value, optionally passed through the given callback.
     *
     * @template TValue
     * @template TReturn
     *
     * @param TValue $value
     * @param null|(callable(TValue): (TReturn)) $callback
     * @return ($callback is null ? TValue : TReturn)
     */
    function with(mixed $value, ?callable $callback = null): mixed
    {
        return is_null($callback) ? $value : $callback($value);
    }
}
