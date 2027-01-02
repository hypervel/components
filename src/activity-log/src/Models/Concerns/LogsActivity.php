<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Models\Concerns;

use DateTimeInterface;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Enums\ActivityEvent;
use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\ActivityLog\Support\ActivityLogger;
use Hypervel\ActivityLog\Support\ActivityLogStatus;
use Hypervel\ActivityLog\Support\ChangeDetector;
use Hypervel\ActivityLog\Support\LogOptions;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphMany;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Support\Collection;
use Hypervel\Support\Redactor;
use Hypervel\Support\Str;
use UnitEnum;

use function array_any;
use function array_diff;
use function array_diff_key;
use function array_fill_keys;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_replace;
use function array_unique;
use function array_values;
use function explode;
use function in_array;
use function method_exists;
use function str_contains;
use function str_replace;
use function strrpos;
use function substr;

/**
 * @phpstan-require-extends Model
 */
trait LogsActivity
{
    protected ?LogOptions $activityLogOptions = null;

    /** @var null|list<string> Attributes selected once for the current model event. */
    protected ?array $activityLogAttributes = null;

    public bool $enableLoggingModelsEvents = true;

    /**
     * Get the activity logging options for this model.
     */
    public function getActivityLogOptions(): LogOptions
    {
        return LogOptions::defaults();
    }

    /**
     * Resolve the active activity logging options.
     */
    protected function resolvedActivityLogOptions(): LogOptions
    {
        return $this->activityLogOptions ?? $this->getActivityLogOptions();
    }

    /**
     * Boot the activity logging concern.
     */
    protected static function bootLogsActivity(): void
    {
        static::eventsToBeRecorded()->each(function (string $eventName): void {
            static::$eventName(function (Model $model) use ($eventName): void {
                /** @var Model&self $model */
                $model->activityLogOptions = $model->getActivityLogOptions();

                try {
                    if (! $model->shouldLogEvent($eventName)) {
                        return;
                    }

                    $description = $model->getDescriptionForEvent($eventName);

                    if ($description === '') {
                        return;
                    }

                    $changes = $model->buildChanges($eventName);

                    if ($model->shouldSkipEmptyLog($changes)) {
                        return;
                    }

                    Container::getInstance()
                        ->make(ActivityLogger::class)
                        ->useLog($model->getLogNameToUse())
                        ->event($eventName)
                        ->performedOn($model)
                        ->withChanges($changes)
                        ->log($description);
                } finally {
                    $model->activityLogOptions = null;
                }
            });
        });
    }

    /**
     * Disable activity logging for this model instance.
     */
    public function disableLogging(): self
    {
        $this->enableLoggingModelsEvents = false;

        return $this;
    }

    /**
     * Enable activity logging for this model instance.
     */
    public function enableLogging(): self
    {
        $this->enableLoggingModelsEvents = true;

        return $this;
    }

    /**
     * Get activities for which this model is the subject.
     *
     * @return MorphMany<ActivityContract&Model, $this>
     */
    public function activitiesAsSubject(): MorphMany
    {
        $activityModel = Container::getInstance()
            ->make(ActivityLogConfiguration::class)
            ->activityModel();

        return $this->morphMany($activityModel, 'subject');
    }

    /**
     * Get the activity description for an event.
     */
    public function getDescriptionForEvent(string $eventName): string
    {
        $description = $this->resolvedActivityLogOptions()->descriptionForEvent;

        return $description === null ? $eventName : $description($eventName);
    }

    /**
     * Get the log name for this model.
     */
    public function getLogNameToUse(): ?string
    {
        return $this->resolvedActivityLogOptions()->logName
            ?? Container::getInstance()
                ->make(ActivityLogConfiguration::class)
                ->defaultLogName();
    }

    /**
     * Get the model events that should be recorded.
     *
     * @return Collection<int, string>
     */
    protected static function eventsToBeRecorded(): Collection
    {
        // @phpstan-ignore staticProperty.notFound (models may define the documented event list), property.staticAccess (virtual DB columns or unknown schemas appear as instance properties)
        $reject = collect(static::$doNotRecordEvents ?? []);

        // @phpstan-ignore staticProperty.notFound (models may define the documented event list), property.staticAccess (virtual DB columns or unknown schemas appear as instance properties)
        if (isset(static::$recordEvents)) {
            return collect(static::$recordEvents)
                ->reject(fn (string $eventName): bool => $reject->contains($eventName));
        }

        $events = collect([
            ActivityEvent::Created->value,
            ActivityEvent::Updated->value,
            ActivityEvent::Deleted->value,
        ]);

        if (collect(class_uses_recursive(static::class))->contains(SoftDeletes::class)) {
            $events->push(ActivityEvent::Restored->value);
        }

        return $events->reject(fn (string $eventName): bool => $reject->contains($eventName));
    }

    /**
     * Determine whether the given model event should be logged.
     */
    protected function shouldLogEvent(string $eventName): bool
    {
        if (! $this->enableLoggingModelsEvents) {
            return false;
        }

        if (Container::getInstance()->make(ActivityLogStatus::class)->disabled()) {
            return false;
        }

        if (! in_array(
            $eventName,
            [ActivityEvent::Created->value, ActivityEvent::Updated->value],
            true,
        )) {
            return true;
        }

        if ($this->isRestoring()) {
            return false;
        }

        return $this->hasChangedAttributesBeyondIgnored();
    }

    /**
     * Determine whether the model is being restored.
     */
    protected function isRestoring(): bool
    {
        return method_exists($this, 'isBeingRestored') && $this->isBeingRestored();
    }

    /**
     * Determine whether meaningful attributes changed.
     */
    protected function hasChangedAttributesBeyondIgnored(): bool
    {
        // Created fires before Eloquent has changes; updated fires after they are synced.
        $changes = $this->getChanges() ?: $this->attributes;
        $meaningfulChanges = array_diff_key(
            $changes,
            array_flip($this->resolvedActivityLogOptions()->dontLogIfAttributesChangedOnly),
        );

        return $meaningfulChanges !== [];
    }

    /**
     * Get the attributes that should be logged.
     *
     * @return list<string>
     */
    public function attributesToBeLogged(): array
    {
        $restoreOptions = $this->activityLogOptions === null;

        if ($restoreOptions) {
            $this->activityLogOptions = $this->getActivityLogOptions();
        }

        try {
            $attributes = array_unique(array_diff(
                array_merge($this->fillableAttributes(), $this->unguardedAttributes(), $this->explicitAttributes()),
                $this->excludedAttributes(),
            ));

            $options = $this->resolvedActivityLogOptions();
            if ($options->logFillable || $options->logUnguarded || in_array('*', $options->logAttributes, true)) {
                $redactor = Container::getInstance()->make(Redactor::class);
                $explicit = array_flip($options->logAttributes);

                foreach ($attributes as $index => $attribute) {
                    if (isset($explicit[$attribute])) {
                        continue;
                    }

                    $sensitive = str_contains($attribute, '->')
                        ? array_any(explode('->', $attribute), $redactor->isCredential(...))
                        : $redactor->isCredential($attribute);
                    if ($sensitive) {
                        unset($attributes[$index]);
                    }
                }
            }

            return array_values($attributes);
        } finally {
            if ($restoreOptions) {
                $this->activityLogOptions = null;
            }
        }
    }

    /**
     * Get fillable attributes selected for logging.
     *
     * @return array<string>
     */
    protected function fillableAttributes(): array
    {
        if (! $this->resolvedActivityLogOptions()->logFillable) {
            return [];
        }

        return $this->getFillable();
    }

    /**
     * Get unguarded attributes selected for logging.
     *
     * @return list<string>
     */
    protected function unguardedAttributes(): array
    {
        if (! $this->resolvedActivityLogOptions()->logUnguarded) {
            return [];
        }

        if (static::isUnguarded()) {
            return array_keys($this->attributes);
        }

        if (in_array('*', $this->getGuarded(), true)) {
            return [];
        }

        return array_values(array_diff(array_keys($this->attributes), $this->getGuarded()));
    }

    /**
     * Get explicitly selected attributes.
     *
     * @return list<string>
     */
    protected function explicitAttributes(): array
    {
        $attributes = $this->resolvedActivityLogOptions()->logAttributes;

        if ($attributes === []) {
            return [];
        }

        $explicit = array_values(array_diff($attributes, ['*']));

        if (in_array('*', $attributes, true)) {
            $explicit = array_merge($explicit, array_keys($this->attributes));
        }

        return $explicit;
    }

    /**
     * Get attributes excluded from logging.
     *
     * @return list<string>
     */
    protected function excludedAttributes(): array
    {
        return array_merge(
            $this->resolvedActivityLogOptions()->logExceptAttributes,
            Container::getInstance()
                ->make(ActivityLogConfiguration::class)
                ->defaultExceptAttributes(),
        );
    }

    /**
     * Build the changes for an activity event.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function buildChanges(string $processingEvent): array
    {
        $attributes = $this->attributesToBeLogged();
        $shouldRefresh = $this->shouldRefreshBeforeLogging($processingEvent);

        $options = $this->resolvedActivityLogOptions();
        // Counter writes have already advanced their originals before updated listeners run.
        $oldRawAttributes = $this->isUpdatedEvent($processingEvent)
            ? $this->getPrevious() + array_diff_key($this->getRawOriginal(), $this->getChanges())
            : null;

        $this->activityLogAttributes = $attributes;

        try {
            $current = $this->resolveModelForLogging($processingEvent);
        } finally {
            $this->activityLogAttributes = null;
        }

        if ($current !== $this) {
            // A snapshot override may return an application-owned model.
            $current = clone $current;
            $current->activityLogOptions = $options;
            $attributes = $current->attributesToBeLogged();
        }

        if ($processingEvent === ActivityEvent::Restored->value && ! $shouldRefresh && $options->attributeRawValues !== []) {
            // finishSave may already have merged cached casts over the bytes written during restore.
            $current = clone $current;
            $current->attributes = array_replace(
                $current->attributes,
                array_intersect_key($this->getChanges(), array_flip($options->attributeRawValues)),
            );
        }

        $current->activityLogAttributes = $attributes;
        try {
            $properties = ['attributes' => static::extractChanges($current)];
        } finally {
            $current->activityLogAttributes = null;
        }

        if ($oldRawAttributes !== null) {
            // The clone inherits the live model's current cast caches. Syncing
            // would merge those values over this exact pre-update raw snapshot.
            $old = $this->withoutRelations()->setRawAttributes($oldRawAttributes);
            $old->activityLogOptions = $options;
            $old->activityLogAttributes = $attributes;
            $oldAttributes = static::extractChanges($old);
            $nullProperties = array_fill_keys(array_keys($properties['attributes']), null);
            $properties['old'] = array_merge($nullProperties, $oldAttributes);
        }

        if ($attributes === [] && $properties['attributes'] === [] && ($properties['old'] ?? []) === []) {
            return [];
        }

        if ($options->logOnlyDirty && isset($properties['old'])) {
            $filtered = ChangeDetector::filterDirty($properties['attributes'], $properties['old']);
            $properties['attributes'] = $filtered['attributes'];
            $properties['old'] = $filtered['old'];
        }

        if ($this->isDeletedEvent($processingEvent)) {
            $properties['old'] = $properties['attributes'];
            unset($properties['attributes']);
        }

        return $properties;
    }

    /**
     * Resolve the current model snapshot for logging.
     */
    protected function resolveModelForLogging(string $processingEvent): static
    {
        if ($processingEvent === ActivityEvent::Retrieved->value) {
            return $this;
        }

        if ($this->shouldRefreshBeforeLogging($processingEvent)) {
            // The write transaction keeps another writer from changing the row
            // between this model's persistence statement and its refresh.
            if ($this->getConnection()->transactionLevel() === 0) {
                throw CouldNotLogActivity::refreshBeforeLoggingRequiresTransaction($this);
            }

            $subject = $this;

            /** @var null|static $current */
            $current = static::withoutEvents(static fn (): ?Model => $subject->fresh());

            return $current ?? throw CouldNotLogActivity::subjectCouldNotBeRefreshed($this);
        }

        $attributes = $this->activityLogAttributes ?? $this->attributesToBeLogged();

        foreach ($attributes as $attribute) {
            if (Str::contains($attribute, '.')) {
                // Direct values already represent this event exactly, but a live
                // model may hold relations loaded before the persistence event.
                return $this->withoutRelations();
            }
        }

        return $this;
    }

    /**
     * Determine whether the event should refresh its current snapshot.
     */
    protected function shouldRefreshBeforeLogging(string $processingEvent): bool
    {
        return $this->resolvedActivityLogOptions()->refreshBeforeLogging
            && in_array(
                $processingEvent,
                [
                    ActivityEvent::Created->value,
                    ActivityEvent::Updated->value,
                    ActivityEvent::Restored->value,
                ],
                true,
            );
    }

    /**
     * Determine whether an empty change set should be skipped.
     *
     * @param array<string, array<string, mixed>> $changes
     */
    protected function shouldSkipEmptyLog(array $changes): bool
    {
        if ($this->resolvedActivityLogOptions()->logEmptyChanges) {
            return false;
        }

        if (($changes['attributes'] ?? []) !== []) {
            return false;
        }

        return ($changes['old'] ?? []) === [];
    }

    /**
     * Determine whether an event is an update.
     */
    protected function isUpdatedEvent(string $processingEvent): bool
    {
        return $processingEvent === ActivityEvent::Updated->value;
    }

    /**
     * Determine whether an event is a deletion.
     */
    protected function isDeletedEvent(string $processingEvent): bool
    {
        return $processingEvent === ActivityEvent::Deleted->value;
    }

    /**
     * Extract selected changes from a model.
     *
     * @return array<string, mixed>
     */
    public static function extractChanges(Model $model): array
    {
        /** @var Model&self $model */
        $options = $model->resolvedActivityLogOptions();

        return static::extractChangesForAttributes(
            $model,
            $model->activityLogAttributes ?? $model->attributesToBeLogged(),
            $options,
        );
    }

    /**
     * Extract selected model attributes.
     *
     * @param list<string> $attributes
     * @return array<string, mixed>
     */
    protected static function extractChangesForAttributes(
        Model $model,
        array $attributes,
        LogOptions $options,
    ): array {
        if ($attributes === []) {
            return [];
        }

        $rawValues = [];

        foreach ($options->attributeRawValues as $attribute) {
            if (array_key_exists($attribute, $model->attributes)) {
                $rawValues[$attribute] = $model->attributes[$attribute];
            }
        }

        // Normalize cached mutable casts without changing the event model. Raw
        // selections retain persisted bytes even when their setter is nondeterministic.
        $model = clone $model;
        $normalizedAttributes = array_replace($model->getAttributes(), $rawValues);

        // A projected-out column has no known value in this snapshot. Give it a
        // null value on the clone so accessors and casts still run.
        foreach ($attributes as $attribute) {
            if (! str_contains($attribute, '.')) {
                $key = Str::before($attribute, '->');
                if (! array_key_exists($key, $normalizedAttributes)
                    && ! $model->hasGetMutator($key)
                    && ! $model->hasAttributeGetMutator($key)
                    && ! $model->relationLoaded($key)
                    && ! $model->isRelation($key)) {
                    $normalizedAttributes[$key] = null;
                }
            }
        }

        $model->setRawAttributes($normalizedAttributes);

        $changes = [];
        $selected = null;
        $jsonRoots = [];

        foreach ($attributes as $attribute) {
            if (Str::contains($attribute, '.')) {
                $related = ChangeDetector::resolveRelatedModel($model, $attribute);
                $changes[$attribute] = $related === null
                    ? null
                    : static::readAttributeForLogging($related, Str::afterLast($attribute, '.'));

                continue;
            }

            if (Str::contains($attribute, '->')) {
                $selected ??= array_flip($attributes);
                $ancestor = $attribute;

                while (($separator = strrpos($ancestor, '->')) !== false) {
                    $ancestor = substr($ancestor, 0, $separator);

                    if (isset($selected[$ancestor])) {
                        continue 2;
                    }
                }

                [$root, $path] = explode('->', $attribute, 2);
                $jsonRoots[$root] ??= ChangeDetector::jsonPathRoot(static::readAttributeForLogging($model, $root));

                data_set(
                    $changes,
                    str_replace('->', '.', $attribute),
                    data_get($jsonRoots[$root], str_replace('->', '.', $path)),
                );

                continue;
            }

            $changes += static::resolveAttributeValue($model, $attribute, $options);
        }

        return $changes;
    }

    /**
     * Resolve one model attribute value.
     *
     * @return array<string, mixed>
     */
    protected static function resolveAttributeValue(
        Model $model,
        string $attribute,
        LogOptions $options,
    ): array {
        if (in_array($attribute, $options->attributeRawValues, true)) {
            return [$attribute => $model->getAttributeFromArray($attribute)];
        }

        return [$attribute => static::readAttributeForLogging($model, $attribute)];
    }

    /**
     * Read a selected model attribute in the form recorded in an activity.
     */
    protected static function readAttributeForLogging(Model $model, string $attribute): mixed
    {
        $value = $model->getAttribute($attribute);

        return $value === null ? null : static::formatAttributeValue($model, $attribute, $value);
    }

    /**
     * Format one model attribute value for storage.
     */
    protected static function formatAttributeValue(
        Model $model,
        string $attribute,
        mixed $value,
    ): mixed {
        if ($model->hasCast($attribute)) {
            $cast = $model->getCasts()[$attribute];

            if ($value instanceof UnitEnum && $model->isEnumCastable($attribute)) {
                return $model->getStorableEnumValue($cast, $value);
            }

            if ($value instanceof DateTimeInterface
                && ($model->isCustomDateTimeCast($cast) || $model->isImmutableCustomDateTimeCast($cast))) {
                return $model->asDateTime($value)->format(explode(':', $cast, 2)[1]);
            }

            if ($model->isClassSerializable($attribute) && ! $model->hasAnyGetMutator($attribute)) {
                return $model->serializeClassCastableAttribute($attribute, $value);
            }
        }

        if ($model->isDateAttribute($attribute)
            && ($value instanceof DateTimeInterface || ! $model->hasAnyGetMutator($attribute))) {
            return $model->serializeDate($model->asDateTime($value));
        }

        return $value;
    }
}
