<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Support;

use Hypervel\ActivityLog\Actions\LogActivityAction;
use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Config\Repository;
use Hypervel\Testbench\Foundation\Env;
use Hypervel\Tests\ActivityLog\Models\InvalidActivity;
use Hypervel\Tests\ActivityLog\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function dirname;

class ActivityLogConfigurationTest extends TestCase
{
    public function testReturnsEveryTypedDefault(): void
    {
        $configuration = $this->configuration();

        $this->assertTrue($configuration->enabled());
        $this->assertSame(365, $configuration->cleanAfterDays());
        $this->assertSame(1000, $configuration->cleanBatchSize());
        $this->assertSame('default', $configuration->defaultLogName());
        $this->assertNull($configuration->defaultAuthDriver());
        $this->assertFalse($configuration->includeSoftDeletedSubjects());
        $this->assertSame(Activity::class, $configuration->activityModel());
        $this->assertSame([], $configuration->defaultExceptAttributes());
        $this->assertFalse($configuration->bufferEnabled());
        $this->assertSame(500, $configuration->bufferBatchSize());
    }

    public function testCastsEnvironmentValuesAtTheConfigBoundary(): void
    {
        $keys = [
            'ACTIVITY_LOG_ENABLED' => '0',
            'ACTIVITY_LOG_CLEAN_BATCH_SIZE' => '17',
            'ACTIVITY_LOG_BUFFER_ENABLED' => '1',
            'ACTIVITY_LOG_BUFFER_BATCH_SIZE' => '23',
        ];
        $previous = [];

        foreach ($keys as $key => $value) {
            $previous[$key] = Env::has($key) ? Env::get($key) : null;
            Env::set($key, $value);
        }

        try {
            $config = require dirname(__DIR__, 3) . '/src/activity-log/config/activity-log.php';
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    Env::forget($key);
                } else {
                    Env::set($key, (string) $value);
                }
            }
        }

        config()->set('activity-log', $config);
        $configuration = $this->configuration();

        $this->assertFalse($configuration->enabled());
        $this->assertSame(17, $configuration->cleanBatchSize());
        $this->assertTrue($configuration->bufferEnabled());
        $this->assertSame(23, $configuration->bufferBatchSize());
    }

    #[DataProvider('invalidPositiveIntegers')]
    public function testRejectsInvalidPositiveIntegers(
        string $key,
        mixed $value,
        string $method,
        string $message,
    ): void {
        config()->set($key, $value);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->configuration()->{$method}();
    }

    /**
     * Provide invalid positive integer configuration.
     *
     * @return array<string, array{string, mixed, string, string}>
     */
    public static function invalidPositiveIntegers(): array
    {
        return [
            'zero retention' => [
                'activity-log.clean_after_days',
                0,
                'cleanAfterDays',
                'Configuration value for key [activity-log.clean_after_days] must be at least 1.',
            ],
            'negative clean batch' => [
                'activity-log.clean_batch_size',
                -1,
                'cleanBatchSize',
                'Configuration value for key [activity-log.clean_batch_size] must be at least 1.',
            ],
            'numeric-string buffer batch' => [
                'activity-log.buffer.batch_size',
                '10',
                'bufferBatchSize',
                'Configuration value for key [activity-log.buffer.batch_size] must be an integer, string given.',
            ],
        ];
    }

    #[DataProvider('invalidNullableStrings')]
    public function testRejectsInvalidNullableStrings(
        string $key,
        mixed $value,
        string $method,
        string $message,
    ): void {
        config()->set($key, $value);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->configuration()->{$method}();
    }

    /**
     * Provide invalid nullable string configuration.
     *
     * @return array<string, array{string, mixed, string, string}>
     */
    public static function invalidNullableStrings(): array
    {
        return [
            'default log name' => [
                'activity-log.default_log_name',
                1,
                'defaultLogName',
                'Configuration value for key [activity-log.default_log_name] must be a string or null, integer given.',
            ],
            'default auth driver' => [
                'activity-log.default_auth_driver',
                [],
                'defaultAuthDriver',
                'Configuration value for key [activity-log.default_auth_driver] must be a string or null, array given.',
            ],
        ];
    }

    public function testPartialNestedBufferConfigurationFailsAtTheMissingRequiredKey(): void
    {
        config()->set('activity-log.buffer', ['enabled' => true]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Configuration value for key [activity-log.buffer.batch_size] must be an integer, NULL given.',
        );

        $this->configuration()->bufferBatchSize();
    }

    #[DataProvider('invalidExcludedAttributes')]
    public function testRejectsInvalidGlobalAttributeExclusions(array $attributes): void
    {
        config()->set('activity-log.default_except_attributes', $attributes);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Configuration value for key [activity-log.default_except_attributes] must be a list of strings.',
        );

        $this->configuration()->defaultExceptAttributes();
    }

    /**
     * Provide invalid global attribute exclusions.
     *
     * @return array<string, array{array<mixed>}>
     */
    public static function invalidExcludedAttributes(): array
    {
        return [
            'associative' => [['password' => true]],
            'non-string member' => [['password', 1]],
        ];
    }

    public function testRejectsNonConcreteOrConstructedActivityModels(): void
    {
        $configuration = $this->configuration();

        foreach ([AbstractConfiguredActivity::class, ConstructedActivity::class] as $model) {
            config()->set('activity-log.activity_model', $model);

            try {
                $configuration->activityModel();
                $this->fail("Expected [{$model}] to be rejected.");
            } catch (InvalidConfiguration $exception) {
                $this->assertStringContainsString($model, $exception->getMessage());
            }
        }
    }

    #[DataProvider('invalidActions')]
    public function testRejectsInvalidActionClasses(string $action): void
    {
        config()->set('activity-log.actions.log_activity', $action);

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage(
            "The configured action [{$action}] must be a concrete subclass of ["
            . LogActivityAction::class . '].',
        );

        $this->configuration()->logActivityAction();
    }

    /**
     * Provide invalid action classes.
     *
     * @return array<string, array{class-string}>
     */
    public static function invalidActions(): array
    {
        return [
            'wrong base' => [stdClass::class],
            'abstract action' => [AbstractLogActivityAction::class],
        ];
    }

    public function testCachesValidatedModelAndActionMetadataForItsLifetime(): void
    {
        config()->set([
            'activity-log.activity_model' => Activity::class,
            'activity-log.actions.log_activity' => CachedLogActivityAction::class,
        ]);
        $configuration = $this->configuration();

        $this->assertSame(Activity::class, $configuration->activityModel());
        $this->assertInstanceOf(
            CachedLogActivityAction::class,
            $configuration->logActivityAction(),
        );

        config()->set([
            'activity-log.activity_model' => InvalidActivity::class,
            'activity-log.actions.log_activity' => ReplacementLogActivityAction::class,
        ]);

        $this->assertSame(Activity::class, $configuration->activityModel());
        $this->assertInstanceOf(
            CachedLogActivityAction::class,
            $configuration->logActivityAction(),
        );
    }

    public function testANewConfigurationServiceReadsReloadedMetadata(): void
    {
        $repository = $this->app->make(Repository::class);
        $configuration = new ActivityLogConfiguration($repository, $this->app);
        config()->set('activity-log.activity_model', Activity::class);

        $this->assertSame(Activity::class, $configuration->activityModel());

        config()->set('activity-log.activity_model', InvalidActivity::class);
        $reloaded = new ActivityLogConfiguration($repository, $this->app);

        $this->expectException(InvalidConfiguration::class);

        $reloaded->activityModel();
    }

    /**
     * Get the worker configuration service.
     */
    protected function configuration(): ActivityLogConfiguration
    {
        return $this->app->make(ActivityLogConfiguration::class);
    }
}

abstract class AbstractConfiguredActivity extends Activity
{
}

class ConstructedActivity extends Activity
{
    public function __construct(string $required)
    {
        parent::__construct();
    }
}

abstract class AbstractLogActivityAction extends LogActivityAction
{
}

class CachedLogActivityAction extends LogActivityAction
{
}

class ReplacementLogActivityAction extends LogActivityAction
{
}
