<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Concurrency;

use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\ActivityLog\Support\ActivityLogStatus;
use Hypervel\ActivityLog\Support\CauserResolver;
use Hypervel\Tests\ActivityLog\Models\User;
use Hypervel\Tests\ActivityLog\TestCase;

use function Hypervel\Coroutine\parallel;
use function spl_object_id;
use function usleep;

class ActivityLogIsolationTest extends TestCase
{
    public function testSiblingCoroutinesIsolateScopedServicesAndState(): void
    {
        $firstCauser = User::query()->firstOrFail();
        $secondCauser = User::query()->findOrFail(2);

        $results = parallel([
            'first' => function () use ($firstCauser): array {
                $status = $this->app->make(ActivityLogStatus::class);
                $resolver = $this->app->make(CauserResolver::class);
                $buffer = $this->app->make(ActivityBuffer::class);
                $status->disable();
                $resolver->setCauser($firstCauser);
                usleep(1000);

                return [
                    'status_id' => spl_object_id($status),
                    'resolver_id' => spl_object_id($resolver),
                    'buffer_id' => spl_object_id($buffer),
                    'disabled' => $status->disabled(),
                    'causer' => $resolver->resolve()?->getKey(),
                ];
            },
            'second' => function () use ($secondCauser): array {
                $status = $this->app->make(ActivityLogStatus::class);
                $resolver = $this->app->make(CauserResolver::class);
                $buffer = $this->app->make(ActivityBuffer::class);
                $status->enable();
                $resolver->setCauser($secondCauser);
                usleep(1000);

                return [
                    'status_id' => spl_object_id($status),
                    'resolver_id' => spl_object_id($resolver),
                    'buffer_id' => spl_object_id($buffer),
                    'disabled' => $status->disabled(),
                    'causer' => $resolver->resolve()?->getKey(),
                ];
            },
        ]);

        $this->assertNotSame($results['first']['status_id'], $results['second']['status_id']);
        $this->assertNotSame($results['first']['resolver_id'], $results['second']['resolver_id']);
        $this->assertNotSame($results['first']['buffer_id'], $results['second']['buffer_id']);
        $this->assertTrue($results['first']['disabled']);
        $this->assertFalse($results['second']['disabled']);
        $this->assertSame($firstCauser->getKey(), $results['first']['causer']);
        $this->assertSame($secondCauser->getKey(), $results['second']['causer']);
        $this->assertNull(ActivityBuffer::current());
        $this->assertFalse($this->app->make(ActivityLogStatus::class)->disabled());
        $this->assertNull($this->app->make(CauserResolver::class)->resolve());
    }

    public function testCopiedContextSharesCauserAndStatusButFinalizesItsOwnBuffer(): void
    {
        $causer = User::query()->firstOrFail();
        $status = $this->app->make(ActivityLogStatus::class);
        $resolver = $this->app->make(CauserResolver::class);
        $buffer = $this->app->make(ActivityBuffer::class);
        config(['activity-log.buffer.enabled' => true]);
        activity()->log('parent');
        $status->disable();
        $resolver->setCauser($causer);

        $result = parallel([
            'child' => function (): array {
                activity()->enableLogging()->log('child');
                activity()->disableLogging();
                $status = $this->app->make(ActivityLogStatus::class);
                $resolver = $this->app->make(CauserResolver::class);
                $buffer = $this->app->make(ActivityBuffer::class);

                return [
                    'status_id' => spl_object_id($status),
                    'resolver_id' => spl_object_id($resolver),
                    'buffer_id' => spl_object_id($buffer),
                    'disabled' => $status->disabled(),
                    'causer' => $resolver->resolve()?->getKey(),
                ];
            },
        ], copyContext: true)['child'];

        $this->assertSame(spl_object_id($status), $result['status_id']);
        $this->assertSame(spl_object_id($resolver), $result['resolver_id']);
        $this->assertNotSame(spl_object_id($buffer), $result['buffer_id']);
        $this->assertSame(['child'], Activity::query()->pluck('description')->all());
        $this->assertSame(1, $buffer->count());
        $this->assertTrue($result['disabled']);
        $this->assertSame($causer->getKey(), $result['causer']);
    }
}
