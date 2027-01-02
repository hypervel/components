<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog;

use Hypervel\ActivityLog\ActivityLogManager;
use Hypervel\ActivityLog\ActivityLogServiceProvider;
use Hypervel\ActivityLog\Commands\CleanActivityLogCommand;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\ActivityLog\Support\ActivityLogger;
use Hypervel\ActivityLog\Support\ActivityLogStatus;
use Hypervel\ActivityLog\Support\CauserResolver;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Queue\Job;
use Hypervel\Events\Dispatcher;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Support\ProviderRegistrations;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_find;
use function dirname;
use function json_decode;

class ActivityLogServiceProviderTest extends TestCase
{
    use VerifiesDoubles;

    #[TestWith([null, null])]
    #[TestWith([true, '9 4 * * *'])]
    public function testCleanupSchedule(?bool $enabled, ?string $expression): void
    {
        if ($enabled !== null) {
            config(['activity-log.cleanup.enabled' => $enabled]);
        }

        $event = array_find($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->command === 'activity-log:clean --force');

        if ($expression === null) {
            $this->assertNull($event);
        } else {
            $this->assertSame($expression, $event?->expression);
            $this->assertTrue($event->runInBackground);
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->onOneServer);
        }
    }

    public function testRegistersExpectedDefaultsAndServiceLifetimes(): void
    {
        $config = $this->app->make('config');

        $this->assertTrue($config->boolean('activity-log.enabled'));
        $this->assertSame(365, $config->integer('activity-log.clean_after_days'));
        $this->assertSame(1000, $config->integer('activity-log.clean_batch_size'));
        $this->assertSame(500, $config->integer('activity-log.buffer.batch_size'));

        $this->assertNotSame(
            $this->app->make(ActivityLogger::class),
            $this->app->make(ActivityLogger::class),
        );
        $this->assertSame(
            $this->app->make(ActivityLogStatus::class),
            $this->app->make(ActivityLogStatus::class),
        );
        $this->assertSame(
            $this->app->make(CauserResolver::class),
            $this->app->make(CauserResolver::class),
        );
        $this->assertSame(
            $this->app->make(ActivityBuffer::class),
            $this->app->make(ActivityBuffer::class),
        );
        $this->assertSame(
            $this->app->make(ActivityLogManager::class),
            $this->app->make(ActivityLogManager::class),
        );
        $this->assertSame(
            $this->app->make(ActivityLogConfiguration::class),
            $this->app->make(ActivityLogConfiguration::class),
        );
    }

    public function testDeclaresProviderDiscoveryInBothManifests(): void
    {
        $root = dirname(__DIR__, 2);
        $rootManifest = json_decode(
            file_get_contents($root . '/composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $splitManifest = json_decode(
            file_get_contents($root . '/src/activity-log/composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        foreach ([$rootManifest, $splitManifest] as $manifest) {
            $this->assertContains(
                ActivityLogServiceProvider::class,
                $manifest['extra']['hypervel']['providers'],
            );
        }
    }

    public function testRegistersConfigurationAndMigrationPublishGroups(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertSame([
            $root . '/src/activity-log/config/activity-log.php' => config_path('activity-log.php'),
        ], $this->app->make(ProviderRegistrations::class)->pathsToPublish(
            ActivityLogServiceProvider::class,
            'activity-log-config',
        ));
        $this->assertSame([
            $root . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php' => database_path(
                'migrations/2026_08_04_000000_create_activity_log_table.php',
            ),
        ], $this->app->make(ProviderRegistrations::class)->pathsToPublish(
            ActivityLogServiceProvider::class,
            'activity-log-migrations',
        ));
    }

    public function testRegistersTheCleanCommand(): void
    {
        $commands = $this->app->make(Kernel::class)->all();

        $this->assertInstanceOf(
            CleanActivityLogCommand::class,
            $commands['activity-log:clean'],
        );
    }

    public function testRegistersOnePassiveJobObserver(): void
    {
        $events = $this->app->make('events');

        $this->assertInstanceOf(Dispatcher::class, $events);
        $this->assertCount(1, $events->getObservers(JobAttempted::class));
    }

    public function testEmptyLifecycleBoundariesDoNotResolveABuffer(): void
    {
        $resolutions = 0;
        $this->app->scoped(
            ActivityBuffer::class,
            static function () use (&$resolutions): never {
                ++$resolutions;

                throw new RuntimeException('buffer resolved');
            },
        );

        $this->assertNull(ActivityBuffer::current());

        $this->app->terminate();
        $this->app->make('events')->dispatch(new JobAttempted(
            'test',
            Double::for(Job::class)->strict(),
        ));

        $this->assertSame(0, $resolutions);
        $this->assertNull(ActivityBuffer::current());
    }
}
