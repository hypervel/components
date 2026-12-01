<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Facades;

use DateTimeInterface;
use Hypervel\ActivityLog\ActivityLogManager;
use Hypervel\Support\Facades\Facade;

/**
 * @method static void flushMacros()
 * @method static bool hasMacro(string $name)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger logger(\BackedEnum|string|null $logName = null)
 * @method static void macro(string $name, callable|object $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger by(\Hypervel\Database\Eloquent\Model|string|int|null $modelOrId)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger byAnonymous()
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger causedBy(\Hypervel\Database\Eloquent\Model|string|int|null $modelOrId)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger causedByAnonymous()
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger createdAt(DateTimeInterface $dateTime)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger disableLogging()
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger enableLogging()
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger event(\Hypervel\ActivityLog\Enums\ActivityEvent|string $event)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger inLog(\BackedEnum|string|null $logName)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger on(\Hypervel\Database\Eloquent\Model $model)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger performedOn(\Hypervel\Database\Eloquent\Model $model)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger setEvent(\Hypervel\ActivityLog\Enums\ActivityEvent|string $event)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger useLog(\BackedEnum|string|null $logName)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger withChanges(array<string, mixed>|\Hypervel\Support\Collection<string, mixed> $changes)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger withProperties(array<string, mixed>|\Hypervel\Support\Collection<string, mixed> $properties)
 * @method static \Hypervel\ActivityLog\Support\ActivityLogger withProperty(string $key, mixed $value)
 *
 * @see \Hypervel\ActivityLog\ActivityLogManager
 *
 * @mixin ActivityLogManager
 */
class ActivityLog extends Facade
{
    /**
     * Preserve the manager and logger's callback, intersection and conditional types through the mixin.
     *
     * @return list<string>
     */
    protected static function ignoredFacadeDocumenterMethods(): array
    {
        return ['beforeLogging', 'defaultCauser', 'log', 'tap', 'unless', 'when', 'withoutLogging'];
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ActivityLogManager::class;
    }
}
