<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Models;

use BackedEnum;
use Carbon\CarbonInterface;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Enums\ActivityEvent;
use Hypervel\ActivityLog\Models\Concerns\HasActivityTenancy;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Attributes\Scope;
use Hypervel\Database\Eloquent\Attributes\Table;
use Hypervel\Database\Eloquent\Attributes\Unguarded;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Hypervel\Database\Eloquent\SoftDeletingScope;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;

use function is_array;

/**
 * @property int|string $id
 * @property null|string $log_name
 * @property string $description
 * @property null|string $subject_type
 * @property null|int|string $subject_id
 * @property null|string $causer_type
 * @property null|int|string $causer_id
 * @property null|string $event
 * @property null|Collection<string, mixed> $attribute_changes
 * @property null|Collection<string, mixed> $properties
 * @property null|CarbonInterface $created_at
 * @property null|CarbonInterface $updated_at
 * @property-read null|Model $causer
 * @property-read null|Model $subject
 */
#[Table('activity_log')]
#[Unguarded]
class Activity extends Model implements ActivityContract
{
    use HasActivityTenancy;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attribute_changes' => 'collection',
            'properties' => 'collection',
        ];
    }

    /**
     * Get the subject of the activity.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        $relation = $this->morphTo();

        if (Container::getInstance()
            ->make(ActivityLogConfiguration::class)
            ->includeSoftDeletedSubjects()) {
            $relation->getQuery()->withoutGlobalScope(SoftDeletingScope::class);
        }

        return $relation;
    }

    /**
     * Get the causer of the activity.
     *
     * @return MorphTo<Model, $this>
     */
    public function causer(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get an activity property.
     */
    public function getProperty(string $propertyName, mixed $defaultValue = null): mixed
    {
        return Arr::get($this->properties ?? [], $propertyName, $defaultValue);
    }

    /**
     * Scope activities to the given log names.
     *
     * @param Builder<static> $query
     * @param array<BackedEnum|string>|BackedEnum|string ...$logNames
     */
    #[Scope]
    protected function inLog(Builder $query, BackedEnum|string|array ...$logNames): void
    {
        $names = [];

        foreach ($logNames as $value) {
            foreach (is_array($value) ? $value : [$value] as $name) {
                $names[] = $name instanceof BackedEnum ? (string) $name->value : $name;
            }
        }

        $query->whereIn('log_name', $names);
    }

    /**
     * Scope activities to the given causer.
     *
     * @param Builder<static> $query
     */
    #[Scope]
    protected function causedBy(Builder $query, Model $causer): void
    {
        $query
            ->where('causer_type', $causer->getMorphClass())
            ->where('causer_id', $causer->getKey());
    }

    /**
     * Scope activities to the given subject.
     *
     * @param Builder<static> $query
     */
    #[Scope]
    protected function forSubject(Builder $query, Model $subject): void
    {
        $query
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey());
    }

    /**
     * Scope activities to the given event.
     *
     * @param Builder<static> $query
     */
    #[Scope]
    protected function forEvent(Builder $query, string|ActivityEvent $event): void
    {
        $query->where('event', $event instanceof ActivityEvent ? $event->value : $event);
    }
}
