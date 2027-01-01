<?php

declare(strict_types=1);

namespace Hypervel\Tests\Doctor\Feature\Diagnostics;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Queue\Queue as QueueContract;
use Hypervel\Doctor\Diagnostics\QueueConnectionIsReachable;
use Hypervel\Doctor\Results\Link;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Doctor\Fixtures\RedisPingServer;
use Hypervel\Tests\Doctor\TestCase;
use Hypervel\Tests\Queue\Fixtures\IntegerQueueName;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function in_array;
use function substr_count;

class QueueConnectionIsReachableTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Use an isolated in-memory database for schema probes.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('database.default', 'sqlite');
        $app->make('config')->set('database.connections.sqlite', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    public function testReportsAMissingDatabaseQueueTable(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database',
                'connection' => null,
                'table' => 'doctor_jobs',
            ],
        ]);

        Schema::dropIfExists('doctor_jobs');

        $result = $this->app->makeTransient(QueueConnectionIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('doctor_jobs', $result->details);
        $this->assertEquals([Link::docs('queues')], $result->links);
    }

    public function testDoesNotInventAMissingDatabaseQueueTableSetting(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database' => ['driver' => 'database']]);

        $result = $this->app->makeTransient(QueueConnectionIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertStringContainsString('database queue table is not configured', $result->details);
    }

    #[DataProvider('failoverConnections')]
    public function testChecksFailoverCapacity(array $children, string $status): void
    {
        config([
            'queue.default' => 'main',
            'queue.connections' => [
                'main' => ['driver' => 'failover', 'connections' => $children],
                'healthy' => ['driver' => 'sync'],
                '0' => ['driver' => 'sync'],
                'broken' => ['driver' => 'unsupported'],
                'nested' => ['driver' => 'failover', 'connections' => ['healthy', 'broken', 'broken']],
            ],
        ]);

        $result = $this->app->makeTransient(QueueConnectionIsReachable::class)->check();

        $this->assertSame($status, $result->status->value, $result->details ?? $result->summary);

        if (in_array('broken', $children, true) || in_array('nested', $children, true)) {
            $this->assertSame(1, substr_count($result->details, '[broken]'));
        }

        if (in_array(null, $children, true) || in_array('', $children, true)) {
            $this->assertStringContainsString('Circular queue connection definition', $result->details);
        }
    }

    /**
     * Provide healthy, degraded, failed, and invalid failover graphs.
     */
    public static function failoverConnections(): array
    {
        return [
            'healthy' => [['healthy'], 'pass'],
            'dead primary' => [['broken', 'healthy'], 'warn'],
            'dead backup' => [['healthy', 'broken'], 'warn'],
            'all unavailable' => [['broken', 'missing'], 'fail'],
            'nested and repeated' => [['nested', 'healthy'], 'warn'],
            'empty' => [[], 'fail'],
            'cycle beside healthy' => [['main', 'healthy'], 'fail'],
            'implicit null child' => [['null'], 'pass'],
            'enum child' => [[IntegerQueueName::Zero], 'pass'],
            'default child cycle' => [[null], 'fail'],
            'empty child selects default' => [[''], 'fail'],
        ];
    }

    #[TestWith(['queue', 'queue'])]
    #[TestWith([null, 'default'])]
    public function testReportsRedisQueuesWhenTheServerRejectsThePing(?string $configured, string $expected): void
    {
        config([
            'queue.default' => 'redis',
            'queue.connections.redis' => ['driver' => 'redis', 'connection' => $configured],
        ]);
        $result = RedisPingServer::check($this->app->makeTransient(QueueConnectionIsReachable::class), $expected, '-ERR max number of clients reached');

        $this->assertSame('fail', $result->status->value);
        $this->assertSame("[redis]: Redis connection [{$expected}] rejected PING: ERR max number of clients reached", $result->details);
    }

    public function testReportsAMissingQueueDriver(): void
    {
        config(['queue.default' => 'remote', 'queue.connections.remote' => []]);

        $result = $this->app->makeTransient(QueueConnectionIsReachable::class)->check();

        $this->assertSame('fail', $result->status->value);
        $this->assertSame('[remote]: The [remote] queue connection does not have a driver.', $result->details);
    }

    public function testBuiltInNullConnectionNeedsNoConfigurationRecord(): void
    {
        config(['queue.default' => 'null', 'queue.connections' => []]);

        $this->assertSame('pass', $this->app->makeTransient(QueueConnectionIsReachable::class)->check()->status->value);
    }

    #[DataProvider('remoteQueues')]
    public function testRemoteQueuesMustCompleteAReadOnlyOperation(string $driver, bool $fails): void
    {
        config(['queue.default' => 'remote', 'queue.connections.remote' => ['driver' => $driver]]);
        $queue = Double::for(QueueContract::class)->strict();
        $probe = $queue->expects('size')->with(Argument::none());

        if ($fails) {
            $probe->throws(new RuntimeException('Queue service is unreachable.'));
        } else {
            $probe->returns(0);
        }

        Queue::shouldReceive('connection')->with('remote')->andReturn($queue);

        $result = $this->app->makeTransient(QueueConnectionIsReachable::class)->check();

        $this->assertSame($fails ? 'fail' : 'pass', $result->status->value);

        if ($fails) {
            $this->assertStringContainsString('Queue service is unreachable.', $result->details);
        }
    }

    /**
     * Provide reachable and failing lazy queue transports.
     */
    public static function remoteQueues(): array
    {
        return [['sqs', false], ['sqs', true], ['beanstalkd', false], ['beanstalkd', true]];
    }
}
