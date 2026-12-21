<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Actions;

use Closure;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Str;
use Stringable;

use function Hypervel\Support\enum_value;
use function in_array;
use function is_scalar;
use function method_exists;
use function preg_replace_callback;
use function strpos;
use function substr;

class LogActivityAction
{
    protected const string PLACEHOLDER_PATTERN = '/:[a-z0-9._-]+(?<![.])/i';

    /** @var list<Closure(ActivityContract&Model): void> */
    protected static array $beforeLoggingCallbacks = [];

    public function __construct(
        protected ActivityLogConfiguration $configuration,
        protected Container $container,
    ) {
    }

    /**
     * Register a callback to run before an activity is persisted.
     *
     * The callback persists in a static property for the worker lifetime
     * and affects every subsequent request.
     *
     * @param Closure(ActivityContract&Model): void $callback
     */
    #[BootOnly]
    public static function beforeLogging(Closure $callback): void
    {
        static::$beforeLoggingCallbacks[] = $callback;
    }

    // REMOVED: clearBeforeLoggingCallbacks() duplicated package test cleanup;
    // flushState() is the single reset for this worker-lifetime registry.

    /**
     * Prepare and persist an activity.
     */
    public function execute(ActivityContract&Model $activity, string $description): ActivityContract&Model
    {
        $activity->setAttribute(
            'description',
            $this->resolveDescription($activity, $description),
        );

        $this->transformChanges($activity);

        $this->beforeActivityLogged($activity);

        foreach (static::$beforeLoggingCallbacks as $callback) {
            $callback($activity);
        }

        $this->save($activity);

        return $activity;
    }

    /**
     * Resolve placeholders in the activity description.
     */
    protected function resolveDescription(ActivityContract&Model $activity, string $description): string
    {
        $activityDescription = $activity->getAttribute('description');

        return $this->replacePlaceholders(
            $activityDescription === null ? $description : (string) $activityDescription,
            $activity,
        );
    }

    /**
     * Transform activity changes before persistence.
     */
    protected function transformChanges(ActivityContract&Model $activity): void
    {
    }

    /**
     * Invoke the subject's activity hook when available.
     */
    protected function beforeActivityLogged(ActivityContract&Model $activity): void
    {
        $subject = $activity->getRelationValue('subject');

        if (! $subject instanceof Model) {
            return;
        }

        if (! method_exists($subject, 'beforeActivityLogged')) {
            return;
        }

        $subject->beforeActivityLogged(
            $activity,
            $activity->getAttribute('event') ?? '',
        );
    }

    /**
     * Persist or buffer the activity.
     */
    protected function save(ActivityContract&Model $activity): void
    {
        // REMOVED: Spatie defers to the subject's transaction across connections.
        // Only the activity connection owns this write. Atomic audits share the
        // subject's transaction; durable delivery to another database needs an outbox.
        $tenancy = $this->configuration->tenancyIntegration();

        // A later flush cannot write on behalf of the import finalizer.
        if ($this->shouldBuffer() && ! $tenancy?->requiresImmediateWrite($activity)) {
            $this->container->make(ActivityBuffer::class)->add($activity);

            return;
        }

        // Ordinary saves rely on TenantScopedObserver; bypassed calls still require an explicit owner.
        if ($tenancy !== null && $tenancy->isBypassed()) {
            $tenancy->prepareForWrite($activity);
        }

        if (! $activity->save()) {
            throw CouldNotLogActivity::activityCouldNotBePersisted();
        }
    }

    /**
     * Determine whether activities should be buffered.
     */
    protected function shouldBuffer(): bool
    {
        return $this->configuration->bufferEnabled();
    }

    /**
     * Replace supported placeholders in a description.
     */
    protected function replacePlaceholders(string $description, ActivityContract&Model $activity): string
    {
        /** @var string $resolved */
        $resolved = preg_replace_callback(self::PLACEHOLDER_PATTERN, function (array $matches) use ($activity): string {
            $match = $matches[0];

            $attribute = Str::before(Str::after($match, ':'), '.');

            if (! in_array($attribute, ['subject', 'causer', 'properties'], true)) {
                return $match;
            }

            $propertyName = substr($match, strpos($match, '.') + 1);

            $attributeValue = $activity->getAttribute($attribute);

            if ($attributeValue === null) {
                return $match;
            }

            $value = data_get($attributeValue, $propertyName, $match);

            $value = enum_value($value);

            return $value === null || is_scalar($value) || $value instanceof Stringable ? (string) $value : $match;
        }, $description);

        return $resolved;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$beforeLoggingCallbacks = [];
    }
}
