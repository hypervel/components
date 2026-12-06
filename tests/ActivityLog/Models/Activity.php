<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Models;

use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Enums\ActivityEvent;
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

use function array_push;

#[Table('activity_log')]
#[Unguarded]
class Activity extends Model implements ActivityContract
{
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
     * Get the activity subject.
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
     * Get the activity causer.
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
        $properties = $this->getAttribute('properties');

        return Arr::get($properties?->toArray() ?? [], $propertyName, $defaultValue);
    }

    /**
     * Scope activities to the given log names.
     *
     * @param array<string>|string ...$logNames
     */
    #[Scope]
    protected function inLog(Builder $query, string|array ...$logNames): void
    {
        $names = [];

        foreach ($logNames as $value) {
            array_push($names, ...(array) $value);
        }

        $query->whereIn('log_name', $names);
    }

    /**
     * Scope activities to the given causer.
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
     */
    #[Scope]
    protected function forEvent(Builder $query, string|ActivityEvent $event): void
    {
        $query->where('event', $event instanceof ActivityEvent ? $event->value : $event);
    }

    /**
     * Get the custom property attribute.
     */
    public function getCustomPropertyAttribute(): mixed
    {
        return $this->getAttribute('attribute_changes');
    }
}
