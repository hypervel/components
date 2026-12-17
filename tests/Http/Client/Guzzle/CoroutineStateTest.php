<?php

declare(strict_types=1);

namespace Hypervel\Tests\Http\Client\Guzzle;

use Aws\Credentials\CredentialProvider;
use Aws\Credentials\Credentials;
use Aws\Exception\CredentialsException;
use Generator;
use GuzzleHttp\Handler\ContextualCurlMultiHandler;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\CancellationException;
use GuzzleHttp\Promise\Coroutine as PromiseCoroutine;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Coroutine\Coroutine as FrameworkCoroutine;
use Hypervel\Engine\Coroutine as EngineCoroutine;
use Hypervel\Http\Client\Guzzle\CoroutineState;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Http\Client\Guzzle\Fixtures\HttpServer;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Coroutine\Channel;
use WeakReference;

use function gc_collect_cycles;
use function Hypervel\Coroutine\parallel;

class CoroutineStateTest extends TestCase
{
    use VerifiesDoubles;

    protected ?HttpServer $server = null;

    /**
     * Close the loopback server in its owning test coroutine.
     */
    protected function tearDownInCoroutine(): void
    {
        $this->server?->close();
    }

    public function testOwnerExitPropagatesCancellationInItsOwnContext(): void
    {
        $url = $this->startServer();
        $callbacks = [];
        [$result] = parallel([static function () use ($url, &$callbacks): array {
            $handler = new CurlMultiHandler;
            $promise = $handler(new Request('GET', $url), ['timeout' => 2]);
            $promise->otherwise(static function () use (&$callbacks): void { $callbacks[] = Coroutine::getCid(); });

            return [$promise, WeakReference::create($handler), Coroutine::getCid()];
        }]);
        [$promise, $handler, $owner] = $result;

        $this->assertSame(PromiseInterface::REJECTED, $promise->getState());
        // The cancellation exception's trace can retain the handler through its arguments.
        unset($promise, $result);
        gc_collect_cycles();
        Utils::queue()->run();
        $this->assertSame([$owner], $callbacks);
        $this->assertNull($handler->get());
    }

    #[DataProvider('ownerExitModes')]
    public function testOwnerExitResetsMemoizedCredentialsForTheNextCaller(bool $cancelOwner): void
    {
        $url = $this->startServer();
        $invocations = 0;
        $provider = CredentialProvider::memoize(static function () use ($url, &$invocations): PromiseInterface {
            ++$invocations;

            return PromiseCoroutine::of(static function () use ($url): Generator {
                yield (new CurlMultiHandler)(new Request('GET', $url), ['timeout' => 2]);
                yield new Credentials('test-key', 'test-secret');
            });
        });

        if ($cancelOwner) {
            $abandoned = null;
            $blocked = new Channel(1);
            $owner = FrameworkCoroutine::create(static function () use ($provider, &$abandoned, $blocked): void {
                $abandoned = $provider();
                $blocked->pop(2);
            });
            try {
                $this->assertTrue(EngineCoroutine::cancelById($owner, true));
                if (Coroutine::exists($owner)) {
                    Coroutine::join([$owner], 2);
                }
            } finally {
                $blocked->close();
            }
        } else {
            [$abandoned] = parallel([static fn (): PromiseInterface => $provider()]);
        }

        try {
            $abandoned->wait();
            $this->fail('The abandoned credential lookup was not canceled.');
        } catch (CancellationException|CredentialsException $exception) {
            $this->assertTrue(
                $exception instanceof CancellationException
                || $exception->getPrevious() instanceof CancellationException,
            );
        }

        $this->assertSame(['test-key'], parallel([static fn (): string => $provider()->wait()->getAccessKeyId()]));
        $this->assertSame(2, $invocations);
    }

    /**
     * Provide normal exit and cancellation before waiting on credentials.
     */
    public static function ownerExitModes(): array
    {
        return [
            'normal exit' => [false],
            'canceled owner' => [true],
        ];
    }

    public function testCancelIncludesWorkTrackedByCancellationCallbacksAfterAFailure(): void
    {
        $state = CoroutineState::forCurrent();
        $failure = new RuntimeException('cancel failed');
        $first = Double::for(PromiseInterface::class)->strict();
        $first->allows('getState')->returns(PromiseInterface::PENDING);
        $first->expects('then')->returns(new Promise);
        $first->expects('cancel')->throws($failure);
        $state->track($first);
        $state->track($first);

        $retry = new Promise;
        $state->track(new Promise(null, static fn () => $state->track($retry)));

        try {
            $state->cancel();
            $this->fail('The cancellation failure was lost.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertSame(PromiseInterface::REJECTED, $retry->getState());
    }

    public function testFinishDrainsAfterFailedCancellationAndPreservesCoroutineCancellation(): void
    {
        $state = CoroutineState::forCurrent();
        $first = new Promise(null, static function () use (&$first): void {
            $first->resolve();

            throw new RuntimeException('late cleanup failure');
        });
        $state->track($first);
        $transfer = (new CurlMultiHandler)(new Request('GET', 'http://127.0.0.1:1'), ['delay' => 60000]);
        $cancellation = new CanceledException('canceled during cleanup');
        $state->queue->add(static fn () => throw $cancellation);

        try {
            $state->finish();
            $this->fail('The coroutine cancellation was lost.');
        } catch (CanceledException $exception) {
            $this->assertSame($cancellation, $exception);
        }
        $this->assertSame(PromiseInterface::REJECTED, $transfer->getState());
        $this->assertTrue($state->queue->isEmpty());
    }

    public function testSettledWorkNeedsNoCallbacksOrCancellation(): void
    {
        $state = CoroutineState::forCurrent();
        $settled = Double::for(PromiseInterface::class)->strict();
        $settled->expects('getState')->returns(PromiseInterface::FULFILLED);

        $state->track($settled);
        $state->finish();
    }

    public function testLateReleaseCannotDropWorkTrackedAfterCancellation(): void
    {
        $state = CoroutineState::forCurrent();
        $promise = Double::for(PromiseInterface::class)->strict();
        $promise->allows('getState')->returns(PromiseInterface::PENDING);
        $promise->expects('then')->times(2)->with(Argument::any(), Argument::capture($release))->returns(new Promise);
        $promise->expects('cancel')->times(2);

        // Reuse the same double to simulate a retry receiving the canceled promise's object ID.
        $state->track($promise);
        $state->queue->add(static fn () => $state->track($promise));
        $state->queue->add($release);
        $state->finish();
    }

    public function testExitCleanupCancelsTransfersCreatedByRetryCallbacks(): void
    {
        $url = $this->startServer();
        $transfers = [];
        $callbacks = [];
        parallel([static function () use ($url, &$transfers, &$callbacks): void {
            $handler = new CurlMultiHandler;
            $first = $transfers[] = $handler(new Request('GET', $url), ['timeout' => 2]);
            $first->otherwise(static function () use ($handler, $url, &$transfers, &$callbacks): PromiseInterface {
                $callbacks[] = 'first';
                $retry = $transfers[] = $handler(new Request('GET', $url), ['timeout' => 2]);
                $retry->otherwise(static function () use (&$callbacks): void {
                    $callbacks[] = 'retry';
                });

                return $retry;
            });
        }]);

        $this->assertSame(['first', 'retry'], $callbacks);
        $this->assertCount(2, $transfers);
        foreach ($transfers as $transfer) {
            $this->assertSame(PromiseInterface::REJECTED, $transfer->getState());
        }
    }

    public function testThrowingExitTaskReportsAndCancelsTransfersWithoutSkippingEarlierDefers(): void
    {
        $url = $this->startServer();
        $failure = new RuntimeException('exit callback failed');
        $reporter = Double::for(ExceptionHandler::class)->strict();
        $reporter->expects('report')->with(Argument::same($failure));
        $this->app->instance(ExceptionHandler::class, $reporter);
        $transfer = null;
        $earlierDeferRan = false;
        $laterTaskRan = false;

        parallel([static function () use ($url, $failure, &$transfer, &$earlierDeferRan, &$laterTaskRan): void {
            FrameworkCoroutine::defer(static function () use (&$earlierDeferRan): void {
                $earlierDeferRan = true;
            });
            Utils::queue()->add(static function () use ($url, $failure, &$transfer): void {
                $transfer = (new CurlMultiHandler)(new Request('GET', $url), ['timeout' => 2]);

                throw $failure;
            });
            Utils::queue()->add(static function () use (&$laterTaskRan): void {
                $laterTaskRan = true;
            });
        }]);

        $this->assertTrue($earlierDeferRan);
        $this->assertTrue($laterTaskRan);
        $this->assertSame(PromiseInterface::REJECTED, $transfer->getState());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExitCleanupRemovesTransfersWhosePromisesWereSettledDirectly(bool $pooled): void
    {
        $created = 0;
        $factory = static function () use (&$created): CurlMultiHandler {
            ++$created;

            return new CurlMultiHandler;
        };
        $handler = $pooled ? new ContextualCurlMultiHandler($factory) : $factory();
        [$settled] = parallel([static function () use ($handler): PromiseInterface {
            $promise = $handler(new Request('GET', 'http://127.0.0.1:1'), ['delay' => 60000]);
            $promise->resolve(new Response(204));

            return $promise;
        }]);

        $this->assertSame(204, $settled->wait()->getStatusCode());
        $next = $handler(new Request('GET', 'http://127.0.0.1:1'), ['delay' => 60000]);
        $next->cancel();
        $this->assertSame(PromiseInterface::REJECTED, $next->getState());
        $this->assertSame(1, $created);
    }

    public function testCanceledTransfersReleaseTheirHandlerAfterTheQueueDrains(): void
    {
        $url = $this->startServer();
        $handler = new CurlMultiHandler;
        $reference = WeakReference::create($handler);
        $promise = $handler(new Request('GET', $url), ['timeout' => 2]);
        $promise->cancel();

        $this->assertSame(PromiseInterface::REJECTED, $promise->getState());
        unset($promise, $handler);
        Utils::queue()->run();
        gc_collect_cycles();

        $this->assertNull($reference->get());
    }

    public function testCompletedTransfersDoNotRetainTheirHandlerUntilCoroutineExit(): void
    {
        $url = $this->startServer();
        $handler = new CurlMultiHandler;
        $reference = WeakReference::create($handler);
        $promise = $handler(new Request('GET', $url), ['timeout' => 2]);

        $this->assertSame('ok', (string) $promise->wait()->getBody());
        unset($promise, $handler);
        gc_collect_cycles();

        $this->assertNull($reference->get());
    }

    /**
     * Start a bounded loopback server on an automatically assigned port.
     */
    protected function startServer(): string
    {
        $this->server = new HttpServer;

        return $this->server->url();
    }
}
