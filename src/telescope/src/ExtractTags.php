<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Broadcasting\BroadcastEvent;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Mail\SendQueuedMailable;
use Hypervel\Notifications\SendQueuedNotifications;
use Hypervel\Support\ClassMetadataCache;
use Hypervel\Support\Collection;
use PropertyHookType;
use ReflectionClass;
use ReflectionException;
use stdClass;

use function array_keys;
use function array_unique;
use function array_values;
use function is_iterable;
use function is_object;
use function method_exists;

class ExtractTags
{
    /**
     * Get the tags for the given object.
     *
     * @return list<string>
     */
    public static function from(mixed $target): array
    {
        if ($tags = static::explicitTags([$target])) {
            return $tags;
        }

        return self::modelTags(static::modelsFor([$target])->all());
    }

    /**
     * Determine the tags for the given job.
     *
     * @return list<string>
     */
    public static function fromJob(mixed $job): array
    {
        if ($tags = static::extractExplicitTags($job)) {
            return $tags;
        }

        return self::modelTags(static::modelsFor(static::targetsFor($job))->all());
    }

    /**
     * Determine the tags for the given array.
     *
     * @param array<array-key, mixed> $data
     * @return list<string>
     */
    public static function fromArray(array $data): array
    {
        $models = [];
        foreach ($data as $value) {
            foreach (static::resolveValue($value) ?? [] as $model) {
                $models[] = $model;
            }
        }

        return self::modelTags($models);
    }

    /**
     * Deduplicate formatted tags without comparing models and their inverse relations.
     *
     * @param array<int, Model> $models
     * @return list<string>
     */
    private static function modelTags(array $models): array
    {
        $tags = [];
        foreach ($models as $model) {
            $tags[FormatModel::given($model)] = true;
        }

        return array_keys($tags);
    }

    /**
     * Extract tags from job object.
     *
     * @return list<string>
     */
    protected static function extractExplicitTags(mixed $job): array
    {
        return $job instanceof CallQueuedListener
            ? static::tagsForListener($job)
            : static::explicitTags(static::targetsFor($job));
    }

    /**
     * Determine tags for the given queued listener.
     *
     * @return list<string>
     */
    protected static function tagsForListener(mixed $job): array
    {
        return array_values(array_unique([
            ...static::from(static::extractListener($job)),
            ...static::from(static::extractEvent($job)),
        ]));
    }

    /**
     * Determine tags for the given job.
     *
     * @param array<int, object> $targets
     * @return list<string>
     */
    protected static function explicitTags(array $targets): array
    {
        $tags = [];
        foreach ($targets as $target) {
            if (! method_exists($target, 'tags')) {
                continue;
            }

            $values = $target->tags();
            if (! is_iterable($values)) {
                continue;
            }

            foreach ($values as $tag) {
                $tags[] = $tag;
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * Get the actual target for the given job.
     *
     * @return list<object>
     */
    protected static function targetsFor(mixed $job): array
    {
        switch (true) {
            case $job instanceof BroadcastEvent:
                return [$job->event];
            case $job instanceof CallQueuedListener:
                return [static::extractEvent($job)];
            case $job instanceof SendQueuedMailable:
                return [$job->mailable];
            case $job instanceof SendQueuedNotifications:
                return [$job->notification];
            default:
                return [$job];
        }
    }

    /**
     * Get the models from the given object.
     *
     * @param array<int, object> $targets
     * @return Collection<int, Model>
     */
    protected static function modelsFor(array $targets): Collection
    {
        $models = [];

        foreach ($targets as $target) {
            foreach (ClassMetadataCache::instanceProperties($target) as $property) {
                if (! $property->isInitialized($target) || $property->hasHook(PropertyHookType::Get)) {
                    continue;
                }

                foreach (static::resolveValue($property->getValue($target)) ?? [] as $model) {
                    $models[] = $model;
                }
            }
        }

        return Collection::make($models);
    }

    /**
     * Extract the listener from a queued job.
     *
     * @throws ReflectionException
     */
    protected static function extractListener(mixed $job): mixed
    {
        return (new ReflectionClass($job->class))->newInstanceWithoutConstructor();
    }

    /**
     * Extract the event from a queued job.
     */
    protected static function extractEvent(mixed $job): mixed
    {
        return isset($job->data[0]) && is_object($job->data[0])
            ? $job->data[0]
            : new stdClass;
    }

    /**
     * Resolve the given value.
     *
     * @return null|Collection<int, Model>
     */
    protected static function resolveValue(mixed $value): ?Collection
    {
        switch (true) {
            case $value instanceof Model:
                return Collection::make([$value]);
            case $value instanceof Collection:
                return $value->flatten()->whereInstanceOf(Model::class);
        }

        return null;
    }
}
