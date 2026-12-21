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

use function is_object;
use function method_exists;

class ExtractTags
{
    /**
     * Get the tags for the given object.
     *
     * @return array<array-key, string>
     */
    public static function from(mixed $target): array
    {
        if ($tags = static::explicitTags([$target])) {
            return $tags;
        }

        return static::modelsFor([$target])->map(function ($model) {
            return FormatModel::given($model);
        })->all();
    }

    /**
     * Determine the tags for the given job.
     *
     * @return array<array-key, string>
     */
    public static function fromJob(mixed $job): array
    {
        if ($tags = static::extractExplicitTags($job)) {
            return $tags;
        }

        return static::modelsFor(static::targetsFor($job))->map(function ($model) {
            return FormatModel::given($model);
        })->all();
    }

    /**
     * Determine the tags for the given array.
     *
     * @param array<array-key, mixed> $data
     * @return array<int, string>
     */
    public static function fromArray(array $data): array
    {
        return Collection::make($data)->map(function ($value) {
            return static::resolveValue($value);
        })->collapse()->filter()->map(function ($model) {
            return FormatModel::given($model);
        })->all();
    }

    /**
     * Extract tags from job object.
     *
     * @return array<array-key, string>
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
     * @return array<array-key, string>
     */
    protected static function tagsForListener(mixed $job): array
    {
        return Collection::make(
            [static::extractListener($job), static::extractEvent($job)]
        )->map(function ($job) {
            return static::from($job);
        })->collapse()->unique()->toArray();
    }

    /**
     * Determine tags for the given job.
     *
     * @param array<int, object> $targets
     * @return array<array-key, string>
     */
    protected static function explicitTags(array $targets): array
    {
        return Collection::make($targets)->map(function ($target) {
            return method_exists($target, 'tags') ? $target->tags() : [];
        })->collapse()->unique()->all();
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
            // Unlike Laravel, a parent's private properties are read too, since the target holds them.
            foreach (ClassMetadataCache::instanceProperties($target) as $property) {
                if (! $property->isInitialized($target) || $property->hasHook(PropertyHookType::Get)) {
                    continue;
                }

                foreach (static::resolveValue($property->getValue($target)) ?? [] as $model) {
                    $models[] = $model;
                }
            }
        }

        return Collection::make($models)->unique();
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
