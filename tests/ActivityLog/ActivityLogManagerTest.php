<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog;

use Hypervel\ActivityLog\Actions\LogActivityAction;
use Hypervel\ActivityLog\ActivityLogManager;
use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Facades\ActivityLog;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\ActivityLog\Support\ActivityLogger;
use Hypervel\ActivityLog\Support\ActivityLogStatus;
use Hypervel\ActivityLog\Support\CauserResolver;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\Models\User;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;

class ActivityLogManagerTest extends TestCase
{
    use VerifiesDoubles;

    public function testManagerAndConfigurationAreWorkerSingletonsButLoggersAreFresh(): void
    {
        $manager = $this->app->make(ActivityLogManager::class);
        $configuration = $this->app->make(ActivityLogConfiguration::class);

        $this->assertSame($manager, $this->app->make(ActivityLogManager::class));
        $this->assertSame($manager, ActivityLog::getFacadeRoot());
        $this->assertSame(
            $configuration,
            $this->app->make(ActivityLogConfiguration::class),
        );
        $this->assertNotSame($manager->logger(), $manager->logger());
        $this->assertNotSame(ActivityLog::logger(), ActivityLog::logger());
    }

    public function testHelperPreservesEmptyAndZeroLogNames(): void
    {
        activity()->log('default name');
        activity('')->log('empty name');
        activity('0')->log('zero name');

        $this->assertSame([
            config('activity-log.default_log_name'),
            '',
            '0',
        ], Activity::query()->orderBy('id')->pluck('log_name')->all());
    }

    public function testFacadeMacrosOperateOnFreshLoggers(): void
    {
        ActivityLog::macro(
            'marked',
            function (string $marker): ActivityLogger {
                return $this->withProperty('marker', $marker);
            },
        );

        $this->assertTrue(ActivityLog::hasMacro('marked'));

        ActivityLog::logger()->marked('first')->log('first activity');
        ActivityLog::logger()->marked('second')->log('second activity');

        $activities = Activity::query()->orderBy('id')->get();

        $this->assertSame('first', $activities[0]->getProperty('marker'));
        $this->assertSame('second', $activities[1]->getProperty('marker'));

        ActivityLog::flushMacros();

        $this->assertFalse(ActivityLog::hasMacro('marked'));
    }

    public function testBootRegistrarsDoNotResolveScopedServicesOrLoggers(): void
    {
        $this->app->bind(
            ActivityLogger::class,
            static fn (): never => throw new RuntimeException('logger resolved'),
        );
        $this->app->scoped(
            CauserResolver::class,
            static fn (): never => throw new RuntimeException('resolver resolved'),
        );

        ActivityLog::macro('registered_only', static fn (): null => null);
        ActivityLog::beforeLogging(static function (): void {
        });

        $this->assertTrue(ActivityLog::hasMacro('registered_only'));
    }

    public function testDefaultCauserIsVisibleToEveryLoggingHook(): void
    {
        $causer = User::query()->firstOrFail();
        $subject = new class extends Article {
            /**
             * Modify the activity before it is logged.
             */
            public function beforeActivityLogged(Activity $activity, string $eventName): void
            {
                $activity->setAttribute(
                    'properties',
                    $activity->properties->put(
                        'subject_hook_causer',
                        $activity->causer?->getKey(),
                    ),
                );
            }
        };
        $this->app->make(CauserResolver::class)->setCauser($causer);
        LogActivityAction::beforeLogging(function (Activity $activity): void {
            $activity->setAttribute(
                'properties',
                $activity->properties->put(
                    'global_callback_causer',
                    $activity->causer?->getKey(),
                ),
            );
        });

        activity()
            ->performedOn($subject)
            ->tap(function (Activity $activity): void {
                $activity->setAttribute(
                    'properties',
                    $activity->properties->put(
                        'tap_causer',
                        $activity->causer?->getKey(),
                    ),
                );
            })
            ->log('Causer :causer.name');

        $activity = Activity::query()->firstOrFail();

        $this->assertSame('Causer name 1', $activity->description);
        $this->assertSame($causer->getKey(), $activity->getProperty('tap_causer'));
        $this->assertSame($causer->getKey(), $activity->getProperty('subject_hook_causer'));
        $this->assertSame($causer->getKey(), $activity->getProperty('global_callback_causer'));
    }

    public function testAnonymousCauserDissociatesAnAlreadyResolvedDefault(): void
    {
        $causer = User::query()->firstOrFail();
        $this->app->make(CauserResolver::class)->setCauser($causer);

        activity()
            ->tap(function (Activity $activity) use ($causer): void {
                $this->assertSame($causer->getKey(), $activity->causer?->getKey());
            })
            ->causedByAnonymous()
            ->log('Causer :causer.name');

        $activity = Activity::query()->firstOrFail();

        $this->assertNull($activity->causer_id);
        $this->assertNull($activity->causer_type);
        $this->assertNull($activity->causer);
        $this->assertSame('Causer :causer.name', $activity->description);
    }

    public function testAvoidsDefaultCauserResolutionForExplicitAnonymousAndDisabledLogs(): void
    {
        $configuration = $this->app->make(ActivityLogConfiguration::class);
        $status = new ActivityLogStatus($configuration);
        $resolver = Double::for(CauserResolver::class)->strict();
        $explicitCauser = Article::query()->firstOrFail();
        $resolver->expects('resolve')
            ->with(Argument::same($explicitCauser))
            ->returns($explicitCauser);

        (new ActivityLogger($configuration, $status, $resolver))
            ->causedBy($explicitCauser)
            ->log('explicit');
        (new ActivityLogger($configuration, $status, $resolver))
            ->causedByAnonymous()
            ->log('anonymous');
        (new ActivityLogger($configuration, $status, $resolver))
            ->disableLogging()
            ->log('disabled');

        $this->assertSame([
            'explicit',
            'anonymous',
        ], Activity::query()->orderBy('id')->pluck('description')->all());
    }

    public function testBuilderResetsAfterADisabledLog(): void
    {
        $logger = activity('transient log')
            ->event('transient event')
            ->withProperty('transient', true)
            ->disableLogging();

        $this->assertNull($logger->log('disabled'));

        $activity = $logger
            ->enableLogging()
            ->log('enabled after reset');

        $this->assertNotNull($activity);
        $this->assertSame(config('activity-log.default_log_name'), $activity->log_name);
        $this->assertNull($activity->event);
        $this->assertSame([], $activity->properties->all());
    }

    public function testBuilderResetsAfterAFailedLog(): void
    {
        $rejectNextSave = true;
        Activity::saving(static function () use (&$rejectNextSave): ?bool {
            if (! $rejectNextSave) {
                return null;
            }

            $rejectNextSave = false;

            return false;
        });
        $logger = activity('transient log')
            ->event('transient event')
            ->withProperty('transient', true);

        try {
            $logger->log('rejected');
            $this->fail('Expected the first activity save to be rejected.');
        } catch (CouldNotLogActivity $exception) {
            $this->assertSame('Could not persist the activity.', $exception->getMessage());
        }

        $activity = $logger->log('persisted after failure');

        $this->assertNotNull($activity);
        $this->assertSame(config('activity-log.default_log_name'), $activity->log_name);
        $this->assertNull($activity->event);
        $this->assertSame([], $activity->properties->all());
    }
}
