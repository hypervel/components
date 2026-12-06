<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Testing;

use Hypervel\ActivityLog\Actions\LogActivityAction;
use Hypervel\ActivityLog\Contracts\Activity as ActivityContract;
use Hypervel\ActivityLog\Support\ActivityLogger;
use Hypervel\Context\CoroutineContext;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Testing\PHPUnit\AfterEachTestSubscriber;
use Hypervel\Tests\ActivityLog\TestCase;

use function Hypervel\Coroutine\parallel;

class TestStateTest extends TestCase
{
    public function testFrameworkCleanupFlushesCallbacksAndMacros(): void
    {
        LogActivityAction::beforeLogging(static function (ActivityContract&Model $activity): void {
            /** @var Collection<string, mixed> $properties */
            $properties = $activity->getAttribute('properties');

            $activity->setAttribute('properties', $properties->put('callback', true));
        });
        ActivityLogger::macro('withTestMarker', function (): ActivityLogger {
            return $this->withProperty('macro', true);
        });

        $beforeCleanup = activity()->withTestMarker()->log('before cleanup');

        $this->assertNotNull($beforeCleanup);
        $this->assertTrue(ActivityLogger::hasMacro('withTestMarker'));
        $this->assertTrue($beforeCleanup->getProperty('callback'));
        $this->assertTrue($beforeCleanup->getProperty('macro'));

        (new class extends AfterEachTestSubscriber {
            public function flushActivityLogState(): void
            {
                parent::flushActivityLogState();
            }
        })->flushActivityLogState();

        $afterCleanup = activity()->log('after cleanup');

        $this->assertNotNull($afterCleanup);
        $this->assertFalse(ActivityLogger::hasMacro('withTestMarker'));
        $this->assertNull($afterCleanup->getProperty('callback'));
        $this->assertNull($afterCleanup->getProperty('macro'));
    }

    public function testBeforeLoggingCallbacksRunInRegistrationOrder(): void
    {
        $steps = [];
        LogActivityAction::beforeLogging(static function () use (&$steps): void {
            $steps[] = 'first';
        });
        LogActivityAction::beforeLogging(static function () use (&$steps): void {
            $steps[] = 'second';
        });

        activity()->log('ordered callbacks');

        $this->assertSame(['first', 'second'], $steps);
    }

    public function testApplicationBatchUuidIsScopedToEachCoroutine(): void
    {
        LogActivityAction::beforeLogging(static function (ActivityContract&Model $activity): void {
            $batchUuid = CoroutineContext::getOrSet(
                '__app.activity-batch-uuid',
                static fn (): string => (string) Str::uuid7(),
            );
            /** @var Collection<string, mixed> $properties */
            $properties = $activity->getAttribute('properties');

            $activity->setAttribute('properties', $properties->put('batch_uuid', $batchUuid));
        });

        $batchUuids = parallel([
            'first request' => static function (): array {
                $first = activity()->log('first request, first activity');
                $second = activity()->log('first request, second activity');

                return [
                    $first?->getProperty('batch_uuid'),
                    $second?->getProperty('batch_uuid'),
                ];
            },
            'second request' => static function (): array {
                $activity = activity()->log('second request activity');

                return [$activity?->getProperty('batch_uuid')];
            },
        ], concurrent: 1);

        $this->assertIsString($batchUuids['first request'][0]);
        $this->assertIsString($batchUuids['first request'][1]);
        $this->assertIsString($batchUuids['second request'][0]);
        $this->assertSame(
            $batchUuids['first request'][0],
            $batchUuids['first request'][1],
        );
        $this->assertNotSame(
            $batchUuids['first request'][0],
            $batchUuids['second request'][0],
        );
    }
}
