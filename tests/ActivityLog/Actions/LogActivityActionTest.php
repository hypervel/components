<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Actions;

use ArrayObject;
use Hypervel\ActivityLog\Actions\LogActivityAction;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Contracts\Container\Container;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\TestCase;
use stdClass;

class LogActivityActionTest extends TestCase
{
    public function testRunsTheLoggingPipelineInOrder(): void
    {
        $steps = new ArrayObject;
        $subject = new class extends Article {
            public ArrayObject $steps;

            /**
             * Modify the activity before it is logged.
             */
            public function beforeActivityLogged(Activity $activity, string $eventName): void
            {
                $this->steps[] = "subject:{$activity->description}:{$eventName}";
                $activity->setAttribute(
                    'properties',
                    $activity->properties->put('subject_hook', true),
                );
            }
        };
        $subject->steps = $steps;
        $subject->setAttribute('name', 'subject name');

        $activity = new Activity;
        $activity->setAttribute('event', 'created');
        $activity->setAttribute('attribute_changes', collect());
        $activity->setAttribute('properties', collect());
        $activity->subject()->associate($subject);

        LogActivityAction::beforeLogging(function (Activity $activity) use ($steps): void {
            $steps[] = 'callback:' . ($activity->getProperty('subject_hook') ? 'after subject' : 'before subject');
        });

        $action = new RecordingLogActivityAction(
            $this->app->make(ActivityLogConfiguration::class),
            $this->app,
            $steps,
        );

        $result = $action->execute($activity, 'Activity for :subject.name');

        $this->assertSame($activity, $result);
        $this->assertSame([
            'transform:Activity for subject name',
            'subject:Activity for subject name:created',
            'callback:after subject',
            'save',
        ], $steps->getArrayCopy());
    }

    public function testImmediateFalseSaveFailsClosed(): void
    {
        $activity = new FalseSavingActivity;
        $activity->setAttribute('attribute_changes', collect());
        $activity->setAttribute('properties', collect());

        $this->expectException(CouldNotLogActivity::class);
        $this->expectExceptionMessage('Could not persist the activity.');

        $this->action()->execute($activity, 'not persisted');
    }

    public function testBuildsAFreshUnboundConfiguredAction(): void
    {
        config()->set('activity-log.actions.log_activity', ConfiguredLogActivityAction::class);
        $configuration = $this->app->make(ActivityLogConfiguration::class);

        $first = $configuration->logActivityAction();
        $second = $configuration->logActivityAction();

        $this->assertInstanceOf(ConfiguredLogActivityAction::class, $first);
        $this->assertInstanceOf(ConfiguredLogActivityAction::class, $second);
        $this->assertNotSame($first, $second);
    }

    public function testHonorsAnExplicitConfiguredActionBinding(): void
    {
        config()->set('activity-log.actions.log_activity', ConfiguredLogActivityAction::class);
        $instance = new ConfiguredLogActivityAction(
            $this->app->make(ActivityLogConfiguration::class),
            $this->app,
        );
        $this->app->instance(ConfiguredLogActivityAction::class, $instance);
        $configuration = $this->app->make(ActivityLogConfiguration::class);

        $this->assertSame($instance, $configuration->logActivityAction());
        $this->assertSame($instance, $configuration->logActivityAction());
    }

    public function testRejectsAnInvalidConfiguredActionBindingResult(): void
    {
        config()->set('activity-log.actions.log_activity', ConfiguredLogActivityAction::class);
        $this->app->bind(
            ConfiguredLogActivityAction::class,
            static fn (): stdClass => new stdClass,
        );

        $this->expectException(InvalidConfiguration::class);
        $this->expectExceptionMessage(
            'The container binding for [' . ConfiguredLogActivityAction::class
            . '] must resolve to [' . LogActivityAction::class . ']; stdClass returned.',
        );

        $this->app
            ->make(ActivityLogConfiguration::class)
            ->logActivityAction();
    }

    /**
     * Create the default logging action.
     */
    protected function action(): LogActivityAction
    {
        return new LogActivityAction(
            $this->app->make(ActivityLogConfiguration::class),
            $this->app,
        );
    }
}

class RecordingLogActivityAction extends LogActivityAction
{
    public function __construct(
        ActivityLogConfiguration $configuration,
        Container $container,
        protected ArrayObject $steps,
    ) {
        parent::__construct($configuration, $container);
    }

    /**
     * Record the change transformation step.
     */
    protected function transformChanges(ActivityContract&Model $activity): void
    {
        $this->steps[] = 'transform:' . $activity->getAttribute('description');
    }

    /**
     * Record the persistence step.
     */
    protected function save(ActivityContract&Model $activity): void
    {
        $this->steps[] = 'save';
    }
}

class FalseSavingActivity extends Activity
{
    /**
     * Reject persistence.
     */
    public function save(array $options = []): bool
    {
        return false;
    }
}

class ConfiguredLogActivityAction extends LogActivityAction
{
}
