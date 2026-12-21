<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog;

use BackedEnum;
use Closure;
use Hypervel\ActivityLog\Actions\LogActivityAction;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Support\ActivityLogger;
use Hypervel\ActivityLog\Support\CauserResolver;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Traits\ForwardsCalls;
use ReflectionException;

// REMOVED: PendingActivityLog retained one mutable builder; this worker-safe
// manager creates a fresh builder for every facade/helper root call.

/**
 * Create fresh activity builders without retaining coroutine-scoped state.
 *
 * @mixin ActivityLogger
 */
class ActivityLogManager
{
    use ForwardsCalls;

    public function __construct(
        protected Container $container,
    ) {
    }

    /**
     * Create a fresh activity logger.
     */
    public function logger(BackedEnum|string|null $logName = null): ActivityLogger
    {
        $logger = $this->container->make(ActivityLogger::class);

        return $logName === null ? $logger : $logger->useLog($logName);
    }

    /**
     * Register a callback to run before an activity is persisted.
     *
     * The callback persists for the worker lifetime and affects every
     * subsequent request.
     *
     * @param Closure(ActivityContract&Model): void $callback
     */
    #[BootOnly]
    public static function beforeLogging(Closure $callback): void
    {
        LogActivityAction::beforeLogging($callback);
    }

    /**
     * Register a macro on activity loggers.
     *
     * The macro persists for the worker lifetime and affects every subsequent
     * request.
     */
    #[BootOnly]
    public static function macro(string $name, callable|object $macro): void
    {
        ActivityLogger::macro($name, $macro);
    }

    /**
     * Mix an object into activity loggers.
     *
     * The macros persist for the worker lifetime and affect every subsequent
     * request.
     *
     * @throws ReflectionException
     */
    #[BootOnly]
    public static function mixin(object $mixin, bool $replace = true): void
    {
        ActivityLogger::mixin($mixin, $replace);
    }

    /**
     * Determine whether an activity logger macro is registered.
     */
    public static function hasMacro(string $name): bool
    {
        return ActivityLogger::hasMacro($name);
    }

    /**
     * Flush activity logger macros.
     *
     * Clearing worker-wide macros while requests are active can make concurrent
     * coroutines resolve different methods.
     */
    #[BootOrTestsOnly]
    public static function flushMacros(): void
    {
        ActivityLogger::flushMacros();
    }

    /**
     * Set the default causer or run a callback with one.
     *
     * @template TResult
     *
     * @param null|Closure(): TResult $callback
     * @return ($callback is null ? $this : TResult)
     */
    public function defaultCauser(Model|int|string|null $causer, ?Closure $callback = null): mixed
    {
        $resolver = $this->container->make(CauserResolver::class);

        if ($callback !== null) {
            return $resolver->withCauser($causer, $callback);
        }

        $resolver->setCauser($causer);

        return $this;
    }

    /**
     * Forward a fluent root call to a fresh activity logger.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardCallTo($this->logger(), $method, $parameters);
    }
}
