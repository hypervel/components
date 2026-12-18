<?php

declare(strict_types=1);

namespace Hypervel\ActivityLog\Support;

use Hypervel\ActivityLog\Actions\CleanActivityLogAction;
use Hypervel\ActivityLog\Actions\LogActivityAction;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\ActivityLog\Integrations\Tenancy\TenancyIntegration;
use Hypervel\ActivityLog\Integrations\Tenancy\TenantCleanActivityLogAction;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tenancy\TenancyManager;
use InvalidArgumentException;
use ReflectionClass;

use function array_all;
use function array_is_list;
use function is_a;
use function is_string;

class ActivityLogConfiguration
{
    /** @var null|class-string<ActivityContract&Model> */
    protected ?string $activityModelClass = null;

    /** @var null|class-string<LogActivityAction> */
    protected ?string $logActivityActionClass = null;

    /** @var null|class-string<CleanActivityLogAction> */
    protected ?string $cleanActivityLogActionClass = null;

    protected ?TenancyIntegration $tenancyIntegration = null;

    public function __construct(
        protected Repository $config,
        protected Container $container,
    ) {
    }

    /**
     * Get the active tenancy integration when Tenancy is enabled.
     *
     * @internal
     */
    public function tenancyIntegration(): ?TenancyIntegration
    {
        if ($this->tenancyIntegration === null && $this->container->bound(TenancyManager::class)) {
            $this->tenancyIntegration = $this->container->make(TenancyIntegration::class);
        }

        return $this->tenancyIntegration;
    }

    /**
     * Get the configured activity model class.
     *
     * @return class-string<ActivityContract&Model>
     */
    public function activityModel(): string
    {
        if ($this->activityModelClass !== null) {
            return $this->activityModelClass;
        }

        $className = $this->config->string('activity-log.activity_model');

        if (! is_a($className, ActivityContract::class, true)
            || ! is_a($className, Model::class, true)) {
            throw InvalidConfiguration::modelIsNotValid($className);
        }

        $reflection = new ReflectionClass($className);

        if (! $reflection->isInstantiable()
            || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
            throw InvalidConfiguration::modelIsNotValid($className);
        }

        return $this->activityModelClass = $className;
    }

    /**
     * Create an instance of the configured activity model.
     */
    public function activityModelInstance(): ActivityContract&Model
    {
        $className = $this->activityModel();

        return new $className;
    }

    /**
     * Resolve a fresh log activity action.
     */
    public function logActivityAction(): LogActivityAction
    {
        $className = $this->logActivityActionClass ??= $this->validatedActionClass(
            'activity-log.actions.log_activity',
            LogActivityAction::class,
        );

        return $this->resolveAction($className, LogActivityAction::class);
    }

    /**
     * Resolve a fresh clean activity log action.
     */
    public function cleanActivityLogAction(): CleanActivityLogAction
    {
        $className = $this->cleanActivityLogActionClass ??= $this->validatedActionClass(
            'activity-log.actions.clean_log',
            CleanActivityLogAction::class,
        );

        if (
            $className === CleanActivityLogAction::class
            && ! $this->container->bound(CleanActivityLogAction::class)
            && ($tenancy = $this->tenancyIntegration()) !== null
            && $tenancy->ownsModel($this->activityModelInstance())
        ) {
            return $this->resolveAction(TenantCleanActivityLogAction::class, CleanActivityLogAction::class);
        }

        return $this->resolveAction($className, CleanActivityLogAction::class);
    }

    /**
     * Determine whether activity logging is enabled.
     */
    public function enabled(): bool
    {
        return $this->config->boolean('activity-log.enabled');
    }

    /**
     * Get the configured activity retention period.
     */
    public function cleanAfterDays(): int
    {
        return $this->positiveInteger('activity-log.clean_after_days');
    }

    /**
     * Get the configured cleanup batch size.
     */
    public function cleanBatchSize(): int
    {
        return $this->positiveInteger('activity-log.clean_batch_size');
    }

    /**
     * Get the default activity log name.
     */
    public function defaultLogName(): ?string
    {
        return $this->config->nullableString('activity-log.default_log_name');
    }

    /**
     * Get the default authentication driver.
     */
    public function defaultAuthDriver(): ?string
    {
        return $this->config->nullableString('activity-log.default_auth_driver');
    }

    /**
     * Determine whether soft-deleted subjects are included.
     */
    public function includeSoftDeletedSubjects(): bool
    {
        return $this->config->boolean('activity-log.include_soft_deleted_subjects');
    }

    /**
     * Get attributes excluded from every activity log.
     *
     * @return list<string>
     */
    public function defaultExceptAttributes(): array
    {
        $attributes = $this->config->array('activity-log.default_except_attributes');

        if (! array_is_list($attributes)
            || ! array_all($attributes, static fn (mixed $attribute): bool => is_string($attribute))) {
            throw new InvalidArgumentException(
                'Configuration value for key [activity-log.default_except_attributes] must be a list of strings.',
            );
        }

        return $attributes;
    }

    /**
     * Determine whether activity buffering is enabled.
     */
    public function bufferEnabled(): bool
    {
        return $this->config->boolean('activity-log.buffer.enabled');
    }

    /**
     * Get the configured activity buffer batch size.
     */
    public function bufferBatchSize(): int
    {
        return $this->positiveInteger('activity-log.buffer.batch_size');
    }

    /**
     * Get a positive integer configuration value.
     */
    protected function positiveInteger(string $key): int
    {
        $value = $this->config->integer($key);

        if ($value < 1) {
            throw new InvalidArgumentException(
                "Configuration value for key [{$key}] must be at least 1.",
            );
        }

        return $value;
    }

    /**
     * Validate a configured action class.
     *
     * @template TAction of object
     *
     * @param class-string<TAction> $expectedBaseClass
     * @return class-string<TAction>
     */
    protected function validatedActionClass(string $configKey, string $expectedBaseClass): string
    {
        $className = $this->config->string($configKey);

        if (! is_a($className, $expectedBaseClass, true)
            || ! (new ReflectionClass($className))->isInstantiable()) {
            throw InvalidConfiguration::actionIsNotValid($className, $expectedBaseClass);
        }

        return $className;
    }

    /**
     * Resolve a configured action.
     *
     * @template TAction of object
     *
     * @param class-string<TAction> $className
     * @param class-string<TAction> $expectedBaseClass
     * @return TAction
     */
    protected function resolveAction(string $className, string $expectedBaseClass): object
    {
        $resolved = $this->container->bound($className)
            ? $this->container->make($className)
            : $this->container->build($className);

        if (! $resolved instanceof $expectedBaseClass) {
            throw InvalidConfiguration::actionBindingIsNotValid(
                $className,
                $expectedBaseClass,
                $resolved,
            );
        }

        return $resolved;
    }
}
