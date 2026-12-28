<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Broadcasting\BroadcastEvent;
use Hypervel\Context\CoroutineContext;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Mail\SendQueuedMailable;
use Hypervel\Notifications\SendQueuedNotifications;
use Hypervel\Support\Arr;
use Hypervel\Support\ClassMetadataCache;
use Hypervel\Support\Collection;
use PropertyHookType;
use ReflectionClass;
use ReflectionProperty;
use stdClass;

use function array_keys;
use function get_class;
use function is_object;
use function method_exists;

class Tags
{
    protected const string CONTEXT_KEY = '__horizon.tags';

    /**
     * Determine the tags for the given job.
     *
     * @return array<int, string>
     */
    public static function for(mixed $job): array
    {
        if ($tags = static::extractExplicitTags($job)) {
            return $tags;
        }

        // Comparing whole models can recurse through inverse relations.
        $tags = [];
        foreach (static::modelsFor(static::targetsFor($job))->all() as $model) {
            $tags[get_class($model) . ':' . $model->getKey()] = true;
        }

        return array_keys($tags);
    }

    /**
     * Extract tags from job object.
     *
     * @return array<int, string>
     */
    public static function extractExplicitTags(mixed $job): array
    {
        return $job instanceof CallQueuedListener
                    ? static::tagsForListener($job)
                    : static::explicitTags(static::targetsFor($job));
    }

    /**
     * Determine tags for the given queued listener.
     *
     * @return array<int, string>
     */
    protected static function tagsForListener(CallQueuedListener $job): array
    {
        $event = static::extractEvent($job);

        static::setEvent($event);

        try {
            return collect([static::extractListener($job), $event])
                ->map(fn ($job) => static::for($job))
                ->collapse()
                ->unique()
                ->toArray();
        } finally {
            static::flushEventState();
        }
    }

    /**
     * Determine tags for the given job.
     *
     * @param array<int, object> $jobs
     * @return array<int, string>
     */
    protected static function explicitTags(array $jobs): array
    {
        return collect($jobs)->map(function ($job) {
            return method_exists($job, 'tags') ? $job->tags(static::getEvent()) : [];
        })->collapse()->unique()->all();
    }

    /**
     * Get the actual target for the given job.
     *
     * @return list<mixed>
     */
    public static function targetsFor(mixed $job): array
    {
        return match (true) {
            $job instanceof BroadcastEvent => [$job->event],
            $job instanceof CallQueuedListener => [static::extractEvent($job)],
            $job instanceof SendQueuedMailable => [$job->mailable],
            $job instanceof SendQueuedNotifications => [$job->notification],
            default => [$job],
        };
    }

    /**
     * Get the models from the given object.
     *
     * @param array<int, mixed> $targets
     * @return Collection<int, Model>
     */
    public static function modelsFor(array $targets): Collection
    {
        $models = [];

        foreach ($targets as $target) {
            // Include private properties declared by parent classes.
            foreach (ClassMetadataCache::instanceProperties($target) as $property) {
                $value = static::getValue($property, $target);

                if ($value instanceof Model) {
                    $models[] = $value;
                } elseif ($value instanceof EloquentCollection) {
                    foreach (Arr::flatten($value->all()) as $model) {
                        if ($model instanceof Model) {
                            $models[] = $model;
                        }
                    }
                }
            }
        }

        return collect($models);
    }

    /**
     * Get the value of the given ReflectionProperty.
     */
    protected static function getValue(ReflectionProperty $property, mixed $target): mixed
    {
        // A getter can run application code or hide the model stored behind it.
        if (! $property->isInitialized($target) || $property->hasHook(PropertyHookType::Get)) {
            return null;
        }

        return $property->getValue($target);
    }

    /**
     * Extract the listener from a queued job.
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
     * Set the event currently being handled.
     */
    protected static function setEvent(object $event): void
    {
        CoroutineContext::set(static::CONTEXT_KEY, $event);
    }

    /**
     * Get the event currently being handled.
     */
    protected static function getEvent(): ?object
    {
        return CoroutineContext::get(static::CONTEXT_KEY);
    }

    /**
     * Flush the event currently being handled.
     */
    protected static function flushEventState(): void
    {
        CoroutineContext::forget(static::CONTEXT_KEY);
    }
}
