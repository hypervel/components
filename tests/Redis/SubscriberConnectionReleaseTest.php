<?php

declare(strict_types=1);

namespace Hypervel\Tests\Redis;

use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Pool\PoolManager as DatabasePoolManager;
use Hypervel\Engine\Channel;
use Hypervel\Redis\Pool\PoolManager;
use Hypervel\Redis\RedisProxy;
use Hypervel\Redis\RedisSentinelFactory;
use Hypervel\Redis\Subscriber\Message;
use Hypervel\Redis\Subscriber\Subscriber;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use WeakReference;

class SubscriberConnectionReleaseTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Configure a pooled session that a subscriber can return while it waits.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.connections.subscriber', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'pool' => ['testing_enabled' => true, 'max_connections' => 1],
        ]);
    }

    public function testSubscriberReleasesIdleSessionsBeforeConnectingAndBeforeEachWait(): void
    {
        $observed = [];
        $observe = function () use (&$observed): void {
            $observed[] = $this->app->make(DatabasePoolManager::class)->pool('subscriber')->getBorrowedCount();
        };
        $channel = Double::for(Channel::class)->strict();
        $previous = null;
        $channel->expects('pop')->times(2)->resolves(function () use (&$previous, $observe): Message|false {
            $observe();

            if ($previous !== null) {
                $this->assertNull($previous->get());

                return false;
            }

            $message = new Message('updates', 'payload');
            $previous = WeakReference::create($message);

            return $message;
        });
        $channel->expects('wasCanceled')->returns(false);
        $subscriber = Double::for(Subscriber::class)->strict();
        $subscriber->closed = false;
        $subscriber->expects('subscribe')->with('updates');
        $subscriber->expects('channel')->returns($channel);
        $subscriber->expects('close');

        $redis = new class($this->app->make(PoolManager::class), 'default', $this->app->make(RedisSentinelFactory::class), $subscriber, $observe) extends RedisProxy {
            /**
             * Create a proxy with the configured subscriber.
             */
            public function __construct(
                PoolManager $poolManager,
                string $name,
                RedisSentinelFactory $sentinelFactory,
                private Subscriber $subscriber,
                private Closure $connecting,
            ) {
                parent::__construct($poolManager, $name, $sentinelFactory);
            }

            /**
             * Return the configured subscriber where the real proxy would connect.
             */
            public function subscriber(): Subscriber
            {
                ($this->connecting)();

                return $this->subscriber;
            }
        };

        $connection = DB::connection('subscriber');
        $connection->selectOne('select 1');

        $redis->subscribe('updates', static function () use ($connection): void {
            $connection->selectOne('select 1');
        });

        $this->assertSame([0, 0, 0], $observed);
    }
}
