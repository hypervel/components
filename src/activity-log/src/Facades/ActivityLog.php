<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Facades;

use Closure;
use DateTimeInterface;
use Hypervel\ActivityLog\ActivityLogManager;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Enums\ActivityEvent;
use Hypervel\ActivityLog\Support\ActivityLogger;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Facade;

/**
 * @template TResult
 *
 * @phpstan-type ActivityModel ActivityContract&Model
 *
 * @method static ActivityLogger logger(?string $logName = null)
 * @method static ActivityLogger performedOn(Model $model)
 * @method static ActivityLogger on(Model $model)
 * @method static ActivityLogger causedBy(Model|string|int|null $modelOrId)
 * @method static ActivityLogger by(Model|string|int|null $modelOrId)
 * @method static ActivityLogger causedByAnonymous()
 * @method static ActivityLogger byAnonymous()
 * @method static ActivityLogger event(string|ActivityEvent $event)
 * @method static ActivityLogger setEvent(string|ActivityEvent $event)
 * @method static ActivityLogger withProperties(array<string, mixed>|Collection<string, mixed> $properties)
 * @method static ActivityLogger withProperty(string $key, mixed $value)
 * @method static ActivityLogger createdAt(DateTimeInterface $dateTime)
 * @method static ActivityLogger useLog(?string $logName)
 * @method static ActivityLogger inLog(?string $logName)
 * @method static ActivityLogger tap(callable $callback, ?string $eventName = null)
 * @method static ActivityLogger enableLogging()
 * @method static ActivityLogger disableLogging()
 * @method static ActivityModel|null log(string $description)
 * @method static ActivityLogger withChanges(array<string, mixed>|Collection<string, mixed> $changes)
 * @method static TResult withoutLogging(Closure(): TResult $callback)
 * @method static void beforeLogging(Closure(ActivityContract&Model): void $callback)
 * @method static ActivityLogManager|TResult defaultCauser(Model|int|string|null $causer, (Closure(): TResult)|null $callback = null)
 * @method static ActivityLogger|TResult when(Closure|mixed|null $value = null, callable|null $callback = null, callable|null $default = null)
 * @method static ActivityLogger|TResult unless(Closure|mixed|null $value = null, callable|null $callback = null, callable|null $default = null)
 * @method static void macro(string $name, object|callable $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static bool hasMacro(string $name)
 * @method static void flushMacros()
 *
 * @see ActivityLogManager
 */
class ActivityLog extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ActivityLogManager::class;
    }
}
