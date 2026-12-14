<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Support;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Enums\ActivityEvent;
use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;

use function call_user_func;

class ActivityLogger
{
    use Conditionable;
    use Macroable;

    protected ?string $defaultLogName = null;

    protected ?string $logName = null;

    protected (ActivityContract&Model)|null $activity = null;

    protected bool $causerResolved = false;

    public function __construct(
        protected ActivityLogConfiguration $configuration,
        protected ActivityLogStatus $logStatus,
        protected CauserResolver $causerResolver,
    ) {
        $this->logName = $this->defaultLogName = $configuration->defaultLogName();
    }

    // REMOVED: setLogStatus() repaired the upstream pending proxy's constructor
    // wiring; this fresh builder receives its scoped status directly.

    /**
     * Set the activity subject.
     */
    public function performedOn(Model $model): static
    {
        $this->getActivity()->subject()->associate($model);

        return $this;
    }

    /**
     * Set the activity subject.
     */
    public function on(Model $model): static
    {
        return $this->performedOn($model);
    }

    /**
     * Set the activity causer.
     */
    public function causedBy(Model|int|string|null $modelOrId): static
    {
        if ($modelOrId === null) {
            return $this;
        }

        $model = $this->causerResolver->resolve($modelOrId);

        $this->getActivity()->causer()->associate($model);
        $this->causerResolved = true;

        return $this;
    }

    /**
     * Set the activity causer.
     */
    public function by(Model|int|string|null $modelOrId): static
    {
        return $this->causedBy($modelOrId);
    }

    /**
     * Remove the activity causer.
     */
    public function causedByAnonymous(): static
    {
        $this->getActivity()->causer()->dissociate();
        $this->causerResolved = true;

        return $this;
    }

    /**
     * Remove the activity causer.
     */
    public function byAnonymous(): static
    {
        return $this->causedByAnonymous();
    }

    /**
     * Set the activity event.
     */
    public function event(string|ActivityEvent $event): static
    {
        return $this->setEvent($event);
    }

    /**
     * Set the activity event.
     */
    public function setEvent(string|ActivityEvent $event): static
    {
        $this->getActivity()->setAttribute(
            'event',
            $event instanceof ActivityEvent ? $event->value : $event,
        );

        return $this;
    }

    /**
     * Set the activity changes.
     *
     * @param array<string, mixed>|Collection<string, mixed> $changes
     */
    public function withChanges(array|Collection $changes): static
    {
        $this->getActivity()->setAttribute('attribute_changes', collect($changes));

        return $this;
    }

    /**
     * Set the activity properties.
     *
     * @param array<string, mixed>|Collection<string, mixed> $properties
     */
    public function withProperties(array|Collection $properties): static
    {
        $this->getActivity()->setAttribute('properties', collect($properties));

        return $this;
    }

    /**
     * Set one activity property.
     */
    public function withProperty(string $key, mixed $value): static
    {
        $activity = $this->getActivity();
        $properties = $activity->getAttribute('properties');

        $properties[$key] = $value;
        $activity->setAttribute('properties', $properties);

        return $this;
    }

    /**
     * Set the activity creation date.
     */
    public function createdAt(DateTimeInterface $dateTime): static
    {
        $activity = $this->getActivity();
        $createdAtColumn = $activity->getCreatedAtColumn()
            ?? throw InvalidConfiguration::activityModelDoesNotHaveCreatedAtColumn(
                $activity::class,
            );

        $activity->setAttribute($createdAtColumn, Date::instance($dateTime));

        return $this;
    }

    /**
     * Set the activity log name.
     */
    public function useLog(BackedEnum|string|null $logName): static
    {
        $this->logName = $logName instanceof BackedEnum ? (string) $logName->value : $logName;
        $this->activity?->setAttribute('log_name', $this->logName);

        return $this;
    }

    /**
     * Set the activity log name.
     */
    public function inLog(BackedEnum|string|null $logName): static
    {
        return $this->useLog($logName);
    }

    /**
     * Modify the pending activity.
     *
     * @param callable(ActivityContract&Model, null|string): void $callback
     */
    public function tap(callable $callback, ?string $eventName = null): static
    {
        $this->useDefaultCauserIfNoneWasGiven();
        call_user_func($callback, $this->getActivity(), $eventName);

        return $this;
    }

    /**
     * Enable activity logging for the current scope.
     */
    public function enableLogging(): static
    {
        $this->logStatus->enable();

        return $this;
    }

    /**
     * Disable activity logging for the current scope.
     */
    public function disableLogging(): static
    {
        $this->logStatus->disable();

        return $this;
    }

    /**
     * Persist the pending activity.
     */
    public function log(string $description): (ActivityContract&Model)|null
    {
        try {
            if ($this->logStatus->disabled()) {
                return null;
            }

            $this->useDefaultCauserIfNoneWasGiven();

            return $this->configuration->logActivityAction()->execute(
                $this->getActivity(),
                $description,
            );
        } finally {
            $this->reset();
        }
    }

    /**
     * Run a callback with activity logging disabled.
     *
     * @template TResult
     *
     * @param Closure(): TResult $callback
     * @return TResult
     */
    public function withoutLogging(Closure $callback): mixed
    {
        $wasDisabled = $this->logStatus->disabled();
        $this->logStatus->disable();

        try {
            return $callback();
        } finally {
            if ($wasDisabled) {
                $this->logStatus->disable();
            } else {
                $this->logStatus->enable();
            }
        }
    }

    /**
     * Get the pending activity.
     */
    protected function getActivity(): ActivityContract&Model
    {
        if ($this->activity === null) {
            $activity = $this->configuration->activityModelInstance();
            $activity->setAttribute('log_name', $this->logName);
            $activity->setAttribute('attribute_changes', collect());
            $activity->setAttribute('properties', collect());

            $this->activity = $activity;
        }

        return $this->activity;
    }

    /**
     * Associate the default causer when no explicit decision was made.
     */
    protected function useDefaultCauserIfNoneWasGiven(): void
    {
        if ($this->causerResolved) {
            return;
        }

        $activity = $this->getActivity();

        if ($activity->getAttribute('causer_id') === null) {
            $causer = $this->causerResolver->resolve();

            if ($causer !== null) {
                $activity->causer()->associate($causer);
            }
        }

        $this->causerResolved = true;
    }

    /**
     * Reset the one-shot builder.
     */
    protected function reset(): void
    {
        $this->activity = null;
        $this->causerResolved = false;
        $this->logName = $this->defaultLogName;
    }
}
