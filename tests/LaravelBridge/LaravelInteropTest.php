<?php

declare(strict_types=1);

namespace Hypervel\Tests\LaravelBridge;

use Hypervel\Bus\DebounceLock;
use Hypervel\Bus\UniqueLock;
use Hypervel\Contracts\Cache\Lock;
use Hypervel\Contracts\Cache\LockProvider;
use Hypervel\Contracts\Database\ModelIdentifier;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\LaravelBridge\LaravelBridgeServiceProvider;
use Hypervel\Queue\CallQueuedHandler;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Failed\FileFailedJobProvider;
use Hypervel\Queue\Jobs\JobContext;
use Hypervel\Queue\Middleware\WithoutOverlapping;
use Hypervel\Queue\Queue;
use Hypervel\Queue\QueueManager;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Context;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\LaravelBridge\Fixtures\RecordOrder;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

use function class_exists;
use function file_get_contents;
use function hash;
use function serialize;
use function unserialize;

// PHP cannot remove the model identifier alias between tests.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[WithConfig('cache.default', 'array')]
class LaravelInteropTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Register a consumer before the bridge to observe provider boot order.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [QueueConsumerProvider::class, LaravelBridgeServiceProvider::class];
    }

    public function testBridgeIsOptInAndCanBeRegisteredOnABootedApplication(): void
    {
        $this->assertFalse(config('laravel-bridge.queue'));
        $this->assertSame('hypervel:queue:overlap:', (new WithoutOverlapping('', lockSeconds: 180))->prefix);
        $this->assertFalse($this->app->bound('Illuminate\Queue\CallQueuedHandler'));
        $this->assertFalse(class_exists('Illuminate\Contracts\Database\ModelIdentifier', false));
        $this->assertContains(
            $this->app->configPath('laravel-bridge.php'),
            $this->app->make(ProviderRegistrations::class)->pathsToPublish(LaravelBridgeServiceProvider::class, 'laravel-bridge-config')
        );

        config(['laravel-bridge.queue' => true]);
        $this->app->register(LaravelBridgeServiceProvider::class, force: true);

        $this->assertInstanceOf(CallQueuedHandler::class, $this->app->make('Illuminate\Queue\CallQueuedHandler'));
        $identifier = unserialize('O:45:"Illuminate\Contracts\Database\ModelIdentifier":5:{s:5:"class";s:16:"App\Models\Order";s:2:"id";i:42;s:9:"relations";a:0:{}s:10:"connection";s:6:"sqlite";s:15:"collectionClass";N;}');
        $this->assertInstanceOf(ModelIdentifier::class, $identifier);
        $this->assertSame('App\Models\Order', $identifier->getClass());
        $this->assertSame(42, $identifier->id);
    }

    /**
     * Enable the bridge after provider registration.
     */
    protected function enableBridge(Application $app): void
    {
        $app->make('config')->set('laravel-bridge.queue', true);
    }

    #[DefineEnvironment('enableBridge')]
    public function testWorkerSignalsAreSharedBeforeProviderBoot(): void
    {
        $this->assertSame('laravel-queue-overlap:', $this->app->make(WithoutOverlapping::class)->prefix);
        $this->artisan('queue:restart')->assertSuccessful();
        $this->assertNotNull($this->app->make('cache')->coordinationStore()->get('illuminate:queue:restart'));

        $manager = $this->app->make(QueueManager::class);
        $manager->pause('orders', 'redis');
        $this->assertTrue($this->app->make('cache')->coordinationStore()->get('illuminate:queue:paused:redis:orders'));
        $this->assertSame(['orders'], $manager->getPausedQueues(['emails', 'orders'], 'redis'));

        $this->app->make('cache')->coordinationStore()->put('illuminate:queues:paused', true, ttl: null);
        $this->assertTrue($manager->isPaused('emails', 'redis'));
        $manager->resumeAll();
        $this->assertFalse($manager->isPaused('emails', 'redis'));
    }

    #[WithConfig('laravel-bridge.queue', true)]
    #[WithConfig('cache.stores.array', ['driver' => 'worker-array'])]
    #[WithConfig('cache.coordination_store', 'array')]
    public function testLaravelPayloadRunsWithItsOwnContextAndAFreshNativeHandler(): void
    {
        $resolutions = 0;
        $this->app->beforeResolving(CallQueuedHandler::class, static function () use (&$resolutions): void {
            ++$resolutions;
        });

        $handler = $this->app->make('Illuminate\Queue\CallQueuedHandler');
        $this->assertNotSame($handler, $this->app->make('Illuminate\Queue\CallQueuedHandler'));
        $this->assertSame(2, $resolutions);

        // Laravel 13.48 SyncQueue::createPayload for RecordOrder(42) with Laravel's
        // Queueable, Context::add('trace_id', 'trace-42') and addUniqueJobInformationToContext().
        $lock = Cache::lock('laravel_unique_job:' . hash('xxh128', 'orders') . ':42', 60, 'order-owner');
        $this->assertTrue($lock->get());
        Context::add('trace_id', 'caller');
        $this->app->make('queue')->connection('sync')->pushRaw(file_get_contents(__DIR__ . '/Fixtures/record-order.json'));

        $this->assertSame('trace-42', Cache::get('order:42'));
        $this->assertSame('caller', Context::get('trace_id'));
        $this->assertFalse($lock->isLocked());
    }

    #[WithConfig('laravel-bridge.queue', true)]
    public function testDispatchUsesLaravelLockKeysAndPayloadMetadata(): void
    {
        $payload = null;
        $this->app->make('events')->listen(JobProcessing::class, static function (JobProcessing $event) use (&$payload): void {
            $payload = $event->job->payload();
        });

        $job = new RecordOrder(42);
        $this->assertTrue((new UniqueLock($this->app->make('cache')))->acquireForDispatch($job));
        $this->app->make('queue')->connection('sync')->push($job);

        $name = hash('xxh128', 'orders');
        $this->assertSame('Illuminate\Queue\CallQueuedHandler@call', $payload['job']);
        $this->assertSame('worker-array', JobContext::hidden($payload, 'laravel_unique_job_cache_store'));
        $this->assertSame("laravel_unique_job:{$name}:42", JobContext::hidden($payload, 'laravel_unique_job_key'));
        $this->assertNotEmpty($job->uniqueLockOwner);
        $this->assertSame(serialize($job->uniqueLockOwner), $payload['illuminate:log:context']['hidden']['laravel_unique_job_lock_owner']);
        $this->assertSame("laravel_debounced_job:{$name}:", DebounceLock::getKey($job));
    }

    #[WithConfig('laravel-bridge.queue', true)]
    public function testOverlapPrefixesSurviveOverridesAndSerialization(): void
    {
        $job = new RecordOrder(42);
        $middleware = new WithoutOverlapping('test', lockSeconds: 180);
        $this->assertSame('laravel-queue-overlap:' . hash('xxh128', 'orders') . ':test', $middleware->getLockKey($job));

        $custom = new class('', lockSeconds: 180) extends WithoutOverlapping {
            public string $prefix = 'custom:';
        };
        $this->assertSame('custom:', $custom->prefix);
        $this->assertSame('explicit:', $custom->withPrefix('explicit:')->prefix);

        $serialized = serialize($middleware);
        Queue::useProtocol(null);
        $this->assertSame('hypervel:queue:overlap:', (new WithoutOverlapping('', lockSeconds: 180))->prefix);
        $this->assertSame('laravel-queue-overlap:', unserialize($serialized)->prefix);
    }

    #[WithConfig('laravel-bridge.queue', true)]
    public function testFileProviderUsesTheSharedLock(): void
    {
        $lock = Double::for(Lock::class)->strict();
        $lock->expects('block')->returns(false);
        $store = Double::for(LockProvider::class)->strict();
        $store->expects('lock')->with('laravel-failed-jobs', 5)->returns($lock);

        $provider = new FileFailedJobProvider($this->app->storagePath('failed.json'), lockProviderResolver: static fn () => $store);
        $provider->forget(42);
    }
}

class QueueConsumerProvider extends ServiceProvider
{
    /**
     * Capture middleware constructed before the bridge provider boots.
     */
    public function boot(): void
    {
        $this->app->instance(WithoutOverlapping::class, new WithoutOverlapping('', lockSeconds: 180));
    }
}
