<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Unit;

use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Http\Request;
use Hypervel\Scout\Searchable;
use Hypervel\Tests\Scout\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;

use function is_int;

class SearchableDispatchTest extends TestCase
{
    use VerifiesDoubles;

    public function testDispatchRunsImmediatelyOutsideARequest(): void
    {
        $executed = false;

        SearchableDispatchFixture::dispatch(static function () use (&$executed): void {
            $executed = true;
        });

        $this->assertTrue($executed);
    }

    public function testRequestJobsRunAfterTheRequestCoroutineInFifoOrder(): void
    {
        $events = [];

        $coroutineId = Coroutine::create(static function () use (&$events): void {
            RequestContext::set(Request::create('/'));

            SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                $events[] = 'save';
            });
            AlternateSearchableDispatchFixture::dispatch(static function () use (&$events): void {
                $events[] = 'delete';
            });

            $events[] = 'response';
        });

        Coroutine::join([$coroutineId], 1);
        $this->assertSame(['response', 'save', 'delete'], $events);
    }

    public function testForkedRequestCoroutineOwnsItsDeferredJobQueue(): void
    {
        $events = [];
        $childId = null;
        $releaseChild = new Channel(1);
        $childBodyFinished = new Channel(1);

        $parentId = Coroutine::create(static function () use (&$events, &$childId, $releaseChild, $childBodyFinished): void {
            RequestContext::set(Request::create('/'));

            SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                $events[] = 'parent job';
            });

            $childId = Coroutine::fork(static function () use (&$events, $releaseChild, $childBodyFinished): void {
                $releaseChild->pop();

                SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                    $events[] = 'child job';
                });

                $events[] = 'child body finished';
                $childBodyFinished->push(true);
            });

            $events[] = 'parent body finished';
        });

        Coroutine::join([$parentId], 1);

        try {
            $this->assertSame(['parent body finished', 'parent job'], $events);
            $this->assertIsInt($childId);
        } finally {
            $releaseChild->push(true);

            if (is_int($childId)) {
                Coroutine::join([$childId], 1);
            }
        }

        $this->assertTrue($childBodyFinished->pop(1));

        $this->assertSame([
            'parent body finished',
            'parent job',
            'child body finished',
            'child job',
        ], $events);
    }

    public function testDeferredOwnerDrainsJobsEnqueuedWhileItIsRunning(): void
    {
        $events = [];

        $coroutineId = Coroutine::create(static function () use (&$events): void {
            RequestContext::set(Request::create('/'));

            SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                $events[] = 'first';
                SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                    $events[] = 'reentrant';
                });
            });
            SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                $events[] = 'second';
            });
        });

        Coroutine::join([$coroutineId], 1);
        $this->assertSame(['first', 'second', 'reentrant'], $events);
    }

    public function testAReportedFailureDoesNotStopLaterJobs(): void
    {
        $exception = new RuntimeException('indexing failed');
        $handler = Double::for(ExceptionHandler::class)->strict();
        $handler->expects('report')->with(Argument::same($exception), []);
        $this->app->instance(ExceptionHandler::class, $handler);
        $events = [];

        $coroutineId = Coroutine::create(static function () use ($exception, &$events): void {
            RequestContext::set(Request::create('/'));

            SearchableDispatchFixture::dispatch(static function () use ($exception): void {
                throw $exception;
            });
            SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                $events[] = 'continued';
            });
        });

        Coroutine::join([$coroutineId], 1);
        $this->assertSame(['continued'], $events);
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'cleanup failed during cancellation')]
    public function testCancellationStopsRemainingDeferredJobs(bool $wrapped): void
    {
        $cancellation = new CanceledException;
        $failure = $wrapped ? new RuntimeException('cleanup failed', previous: $cancellation) : $cancellation;
        $handler = Double::for(ExceptionHandler::class)->strict();
        if ($wrapped) {
            $handler->expects('report')->with(Argument::same($failure));
        } else {
            $handler->expects('report')->never();
        }
        $this->app->instance(ExceptionHandler::class, $handler);
        $events = [];

        $coroutineId = Coroutine::create(static function () use ($failure, &$events): void {
            RequestContext::set(Request::create('/'));

            SearchableDispatchFixture::dispatch(static function () use ($failure, &$events): void {
                $events[] = 'first';
                throw $failure;
            });
            SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                $events[] = 'second';
            });
        });

        Coroutine::join([$coroutineId], 1);
        $this->assertSame(['first'], $events);
    }

    public function testAUserDeferCanCreateANewOwnerAfterTheFirstOwnerDrains(): void
    {
        $events = [];

        $coroutineId = Coroutine::create(static function () use (&$events): void {
            RequestContext::set(Request::create('/'));

            Coroutine::defer(static function () use (&$events): void {
                SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                    $events[] = 'late';
                });
            });

            SearchableDispatchFixture::dispatch(static function () use (&$events): void {
                $events[] = 'initial';
            });
        });

        Coroutine::join([$coroutineId], 1);
        $this->assertSame(['initial', 'late'], $events);
    }
}

class SearchableDispatchFixture
{
    use Searchable;

    public static function dispatch(callable $job): void
    {
        self::dispatchSearchableJob($job);
    }
}

class AlternateSearchableDispatchFixture
{
    use Searchable;

    public static function dispatch(callable $job): void
    {
        self::dispatchSearchableJob($job);
    }
}
