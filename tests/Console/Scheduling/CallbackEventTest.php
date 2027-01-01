<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\Scheduling;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Scheduling\CallbackEvent;
use Hypervel\Console\Scheduling\EventMutex;
use Hypervel\Context\CoroutineContext;
use Hypervel\Engine\Channel;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Cache\Fixtures\CoordinationCache;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function hash;
use function Hypervel\Coroutine\parallel;
use function usleep;

class CallbackEventTest extends TestCase
{
    use VerifiesDoubles;

    protected EventMutex $mutex;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mutex = new EventMutex(CoordinationCache::make());
        $this->app->instance(EventMutex::class, $this->mutex);
    }

    public function testConstructorAcceptsClosure(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);

        $this->assertInstanceOf(CallbackEvent::class, $event);
    }

    public function testConstructorAcceptsCallableArray(): void
    {
        $event = new CallbackEvent($this->mutex, [new CallbackEventTestCallable, 'handle']);

        $this->assertInstanceOf(CallbackEvent::class, $event);
    }

    public function testConstructorAcceptsInvokableObject(): void
    {
        $event = new CallbackEvent($this->mutex, new CallbackEventTestInvokable);

        $this->assertInstanceOf(CallbackEvent::class, $event);
    }

    public function testConstructorAcceptsStringCallable(): void
    {
        $event = new CallbackEvent($this->mutex, 'strlen');

        $this->assertInstanceOf(CallbackEvent::class, $event);
    }

    public function testRunInBackgroundThrowsException(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Scheduled closures can not be run in the background.');

        $event->runInBackground();
    }

    public function testWithoutOverlappingThrowsWhenNoDescription(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs("A scheduled event name is required to prevent overlapping. Use the 'name' method before 'withoutOverlapping'.");

        $event->withoutOverlapping();
    }

    public function testEmptyNameCannotEnableOverlapProtection(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);

        $this->expectException(LogicException::class);
        $event->name('')->withoutOverlapping();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCannotClearTheNameUsedForLocking(bool $singleServer): void
    {
        $event = (new CallbackEvent($this->mutex, fn () => true))->name('0');
        $singleServer ? $event->onOneServer() : $event->withoutOverlapping();

        $this->expectException(LogicException::class);
        $event->description = $singleServer ? null : '';
    }

    public function testWithoutOverlappingSucceedsWithDescription(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);
        $event->name('test-event');

        $result = $event->withoutOverlapping();

        $this->assertSame($event, $result);
    }

    public function testOnOneServerThrowsWhenNoDescription(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs("A scheduled event name is required to only run on one server. Use the 'name' method before 'onOneServer'.");

        $event->onOneServer();
    }

    public function testOnOneServerSucceedsWithDescription(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);
        $event->name('test-event');

        $result = $event->onOneServer();

        $this->assertSame($event, $result);
    }

    public function testGetSummaryForDisplayReturnsDescription(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);
        $event->name('My Scheduled Task');

        $this->assertSame('My Scheduled Task', $event->getSummaryForDisplay());
    }

    public function testGetSummaryForDisplayReturnsCallbackForClosure(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);

        $this->assertSame('Callback', $event->getSummaryForDisplay());
    }

    public function testGetSummaryForDisplayReturnsStringCallback(): void
    {
        $event = new CallbackEvent($this->mutex, 'strlen');

        $this->assertSame('strlen', $event->getSummaryForDisplay());
    }

    public function testMutexNameDefaultsToDescription(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);
        $event->name('unique-task-name');

        $this->assertSame('framework/schedule-' . hash('xxh128', 'unique-task-name'), $event->mutexName());

        $event->createMutexNameUsing('shared-lock');
        $this->assertSame('shared-lock', $event->mutexName());
    }

    public function testMutexNameWithoutDescription(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);

        $this->assertSame('framework/schedule-' . hash('xxh128', ''), $event->mutexName());
    }

    public function testUnnamedCallbackRunsWithoutCheckingForOverlap(): void
    {
        $cache = Double::for(CacheManager::class)->strict();
        $cache->expects('coordinationStore')->never();
        $this->mutex = new EventMutex($cache);

        $event = new CallbackEvent($this->mutex, fn () => true);
        $event->withoutOverlapping = true;

        $this->assertTrue($event->run($this->app));
        $this->assertFalse($event->wasSkippedDueToOverlapping());
    }

    public function testNamedCallbackSkipsWhenLocked(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => true);
        $event->name('test-event')->withoutOverlapping();
        $this->assertNotNull($this->mutex->acquire($event));

        $this->assertNull($event->run($this->app));
        $this->assertTrue($event->wasSkippedDueToOverlapping());
    }

    public function testExecuteRunsClosureAndReturnsResult(): void
    {
        $executed = false;
        $event = new CallbackEvent($this->mutex, function () use (&$executed) {
            $executed = true;
            return 'result';
        });

        $result = $event->run($this->app);

        $this->assertTrue($executed);
        $this->assertSame('result', $result);
    }

    public function testExecuteWithInvokableObject(): void
    {
        $invokable = new CallbackEventTestInvokable;
        $event = new CallbackEvent($this->mutex, $invokable);

        $result = $event->run($this->app);

        $this->assertSame('invoked', $result);
    }

    public function testExecuteCapturesExceptionAndRethrowsOnRun(): void
    {
        $event = new CallbackEvent($this->mutex, function () {
            throw new RuntimeException('Callback failed');
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Callback failed');

        $event->run($this->app);
    }

    public function testCallbackFailureRemainsPrimaryWhenAfterCallbackFails(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => throw new RuntimeException('callback failed'));
        $event->after(fn () => throw new RuntimeException('after callback failed'));

        try {
            $event->run($this->app);
            $this->fail('The callback exception was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('callback failed', $exception->getMessage());
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAfterCallbackCancellationSupersedesCallbackFailure(bool $cleanupThrows): void
    {
        $cancellation = new CanceledException('After callback canceled.');
        $cleanup = $cleanupThrows ? new RuntimeException('After callback cleanup failed.') : null;
        $event = new CallbackEvent($this->mutex, static fn () => throw new RuntimeException('Callback failed.'));
        $event->after(static function () use ($cancellation, $cleanup): never {
            try {
                throw $cancellation;
            } finally {
                if ($cleanup !== null) {
                    throw $cleanup;
                }
            }
        });

        try {
            $event->run($this->app);
            $this->fail('Expected cancellation to supersede the callback failure.');
        } catch (Throwable $exception) {
            $this->assertSame($cleanup ?? $cancellation, $exception);
        }
    }

    public function testConcurrentRunsKeepResultsAndExceptionsIsolated(): void
    {
        $firstReady = new Channel(1);
        $releaseFirst = new Channel(1);
        $event = new CallbackEvent($this->mutex, function () use ($firstReady, $releaseFirst): string {
            if (CoroutineContext::get('__test.callback_event_run') === 'first') {
                $firstReady->push(true);
                $releaseFirst->pop(1.0);

                throw new RuntimeException('first run failed');
            }

            $firstReady->pop(1.0);
            $releaseFirst->push(true);
            usleep(5000);

            return 'second result';
        });

        [$first, $second] = parallel([
            function () use ($event): string {
                CoroutineContext::set('__test.callback_event_run', 'first');

                try {
                    $event->run($this->app);
                } catch (RuntimeException $exception) {
                    return $exception->getMessage();
                }

                return 'did not fail';
            },
            function () use ($event): string {
                CoroutineContext::set('__test.callback_event_run', 'second');

                return $event->run($this->app);
            },
        ]);

        $this->assertSame('first run failed', $first);
        $this->assertSame('second result', $second);
    }

    public function testExecuteWithParameters(): void
    {
        $event = new CallbackEvent(
            $this->mutex,
            static fn (EventMutex $mutex, string $first, string $last): array => [$mutex, $first, $last],
            ['last' => 'Doe', 'first' => 'Jane'],
        );

        $this->assertSame([$this->mutex, 'Jane', 'Doe'], $event->run($this->app));
    }

    public function testExecuteReturnsFalseAsFailure(): void
    {
        $event = new CallbackEvent($this->mutex, fn () => false);

        // When callback returns false, result is false and internal exit code is 1
        $result = $event->run($this->app);

        $this->assertFalse($result);
    }
}

class CallbackEventTestCallable
{
    public function handle(): bool
    {
        return true;
    }
}

class CallbackEventTestInvokable
{
    public function __invoke(): string
    {
        return 'invoked';
    }
}
