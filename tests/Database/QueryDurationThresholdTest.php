<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Carbon\CarbonInterval;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Database\Connection;
use Hypervel\Database\PdoConnection;
use Hypervel\Support\Arr;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Testbench\TestCase;
use PDO;

use function hrtime;

class QueryDurationThresholdTest extends TestCase
{
    protected ?CarbonImmutable $now = null;

    public function testElapsedQueryTimeUsesTheMonotonicClock(): void
    {
        $connection = new QueryDurationConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $elapsed = $connection->elapsedTimeSince(hrtime(true) / 1e9 - 0.001);

        $this->assertGreaterThan(0.0, $elapsed);
        $this->assertLessThan(100.0, $elapsed);
    }

    public function testItCanHandleReachingADurationThresholdInTheDb(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $called = 0;
        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(1.1), function () use (&$called) {
            ++$called;
        });

        $connection->logQuery('xxxx', [], 1.0);
        $connection->logQuery('xxxx', [], 0.1);
        $this->assertSame(0, $called);

        $connection->logQuery('xxxx', [], 0.1);
        $this->assertSame(1, $called);
    }

    public function testItIsOnlyCalledOnce(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $called = 0;
        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(1), function () use (&$called) {
            ++$called;
        });

        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);

        $this->assertSame(1, $called);
    }

    public function testItIsOnlyCalledOnceWhenHandlerRunsAnotherQuery(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $called = 0;

        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(1), function (Connection $connection) use (&$called) {
            ++$called;

            $connection->logQuery('nested', [], 1);
        });

        $connection->logQuery('outer', [], 1);
        $connection->logQuery('outer', [], 1);

        $this->assertSame(1, $called);
    }

    public function testItIsOnlyCalledOnceWhenGivenDateTime(): void
    {
        CarbonImmutable::setTestNow($this->now = CarbonImmutable::create(2017, 6, 27, 13, 14, 15, 'UTC'));

        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $called = 0;
        $connection->whenQueryingForLongerThan($this->now->addMilliseconds(1), function () use (&$called) {
            ++$called;
        });

        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);

        $this->assertSame(1, $called);
    }

    public function testItCanSpecifyMultipleHandlersWithTheSameIntervals(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $called = [];
        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(1), function () use (&$called) {
            $called['a'] = true;
        });
        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(1), function () use (&$called) {
            $called['b'] = true;
        });

        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);

        $this->assertSame([
            'a' => true,
            'b' => true,
        ], $called);
    }

    public function testItCanSpecifyMultipleHandlersWithDifferentIntervals(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $called = [];
        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(1), function () use (&$called) {
            $called['a'] = true;
        });
        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(2), function () use (&$called) {
            $called['b'] = true;
        });

        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);
        $this->assertSame([
            'a' => true,
        ], $called);

        $connection->logQuery('xxxx', [], 1);
        $this->assertSame([
            'a' => true,
            'b' => true,
        ], $called);
    }

    public function testItHasAccessToConnectionInHandler(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'expected-name']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $name = null;
        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(1), function ($connection) use (&$name) {
            $name = $connection->getName();
        });

        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);

        $this->assertSame('expected-name', $name);
    }

    public function testItHasSpecifyThresholdWithFloat(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $called = false;
        $connection->whenQueryingForLongerThan(1.1, function () use (&$called) {
            $called = true;
        });

        $connection->logQuery('xxxx', [], 1.1);
        $this->assertFalse($called);

        $connection->logQuery('xxxx', [], 0.1);
        $this->assertTrue($called);
    }

    public function testItHasSpecifyThresholdWithInt(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $called = false;
        $connection->whenQueryingForLongerThan(2, function () use (&$called) {
            $called = true;
        });

        $connection->logQuery('xxxx', [], 1.1);
        $this->assertFalse($called);

        $connection->logQuery('xxxx', [], 1.0);
        $this->assertTrue($called);
    }

    public function testItCanResetTotalQueryDuration(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));

        $connection->logQuery('xxxx', [], 1.1);
        $this->assertSame(1.1, $connection->totalQueryDuration());
        $connection->logQuery('xxxx', [], 1.1);
        $this->assertSame(2.2, $connection->totalQueryDuration());

        $connection->resetTotalQueryDuration();
        $this->assertSame(0.0, $connection->totalQueryDuration());
    }

    public function testItCanRestoreAlreadyRunHandlers(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $called = 0;
        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(1), function () use (&$called) {
            ++$called;
        });

        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);
        $this->assertSame(1, $called);

        $connection->allowQueryDurationHandlersToRunAgain();
        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);
        $this->assertSame(2, $called);

        $connection->allowQueryDurationHandlersToRunAgain();
        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);
        $connection->logQuery('xxxx', [], 1);
        $this->assertSame(3, $called);
    }

    public function testItCanAccessAllQueriesWhenQueryLoggingIsActive(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'), '', '', ['name' => 'sqlite']);
        $connection->setEventDispatcher($this->app->make(Dispatcher::class));
        $connection->enableQueryLog();
        $queries = [];
        $connection->whenQueryingForLongerThan(CarbonInterval::milliseconds(2), function ($connection, $event) use (&$queries) {
            $queries = Arr::pluck($connection->getQueryLog(), 'query');
            $queries[] = $event->sql;
        });

        $connection->logQuery('foo', [], 1);
        $connection->logQuery('bar', [], 1);
        $connection->logQuery('baz', [], 1);

        $this->assertSame([
            'foo',
            'bar',
            'baz',
        ], $queries);
    }
}

class QueryDurationConnection extends PdoConnection
{
    public function elapsedTimeSince(float $start): float
    {
        return $this->getElapsedTime($start);
    }
}
