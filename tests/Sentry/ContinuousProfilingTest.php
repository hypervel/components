<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry;

use Hypervel\Config\Repository;
use Hypervel\Container\Container;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\Request;
use Hypervel\Sentry\Http\HttpData;
use Hypervel\Sentry\Hub;
use Hypervel\Sentry\State\CoroutineRuntimeContextStorage;
use Hypervel\Sentry\State\RuntimeContextBoundary;
use Hypervel\Sentry\Tracing\Middleware;
use Hypervel\Support\Redactor;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventType;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function array_map;
use function hrtime;

#[RequiresPhpExtension('excimer')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class ContinuousProfilingTest extends TestCase
{
    use VerifiesDoubles;

    /** @var list<Event> */
    private array $events = [];

    public function testTraceLifecycleSharesAWorkerRecordingUntilTheLastRootFinishes(): void
    {
        $hub = $this->traceHub();
        $first = $hub->startTransaction(new TransactionContext('first'));
        $profilerId = $first->getData('profiler_id');

        try {
            $second = $hub->startTransaction(new TransactionContext('second'));
            try {
                $this->assertNotNull($profilerId);
                $this->assertSame($profilerId, $second->getData('profiler_id'));
                $this->assertSame('main', $first->getData('thread.name'));
                $first->finish();
                $this->assertSame($profilerId, Profiles::getInstance()->continuousProfiler()->getProfilerId());
            } finally {
                $second->finish();
            }
        } finally {
            $first->finish();
        }

        $this->assertFalse(Profiles::getInstance()->continuousProfiler()->isRunning());
    }

    public function testDiscardingTheOnlyRootStopsTheWorkerRecording(): void
    {
        $hub = $this->traceHub();
        Container::getInstance()->instance(HubInterface::class, $hub);
        $storage = new CoroutineRuntimeContextStorage;
        SentrySdk::setRuntimeContextStorage($storage);
        (new RuntimeContextBoundary($hub, $storage))->start();
        $httpData = new HttpData(new Redactor, new Repository(['session' => ['cookie' => 'session']]));
        $middleware = new Middleware($httpData, continueAfterResponse: false);
        $request = Request::create('/missing');
        $recorder = Profiles::getInstance()->continuousProfiler();

        try {
            $response = $middleware->handle($request, static fn (): Response => new Response('', 404));
            $this->assertTrue($recorder->isRunning());
            $middleware->terminate($request, $response);
            $this->assertFalse($recorder->isRunning());
        } finally {
            $recorder->stop();
        }
    }

    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function testBindingAClientDecidesAnAlreadyRunningManualSession(bool $duringConstruction, bool $enabled): void
    {
        SentrySdk::init();
        $profiles = Profiles::getInstance();
        $profiles->start();

        try {
            $this->assertTrue($profiles->continuousProfiler()->isRunning());
            $client = ClientBuilder::create([
                'default_integrations' => false,
                'profile_session_sample_rate' => $enabled ? 1.0 : 0.0,
                'transport' => $this->transport(),
            ])->getClient();
            if ($duringConstruction) {
                $hub = new Hub($client);
            } else {
                $hub = new Hub;
                $hub->bindClient($client);
            }
            SentrySdk::setCurrentHub($hub);

            $this->assertSame($enabled, $profiles->continuousProfiler()->isRunning());
            if ($enabled) {
                $deadline = hrtime(true) + 100_000_000;
                while (hrtime(true) < $deadline);
            }
        } finally {
            $profiles->stop();
        }

        $this->assertSame($enabled ? [EventType::profileChunk()] : [], array_map(static fn (Event $event): EventType => $event->getType(), $this->events));
    }

    #[DataProvider('profileStartupFailureProvider')]
    public function testCanceledTransactionStartupReleasesItsContinuousProfilingRoot(string $callbackOption, bool $wrappedCleanupFailure): void
    {
        $hub = $this->traceHub();
        $recorder = Profiles::getInstance()->continuousProfiler();
        $first = $hub->startTransaction(new TransactionContext('first'));
        $cancellation = new CanceledException('Canceled.');

        if ($wrappedCleanupFailure) {
            $cancellation = new RuntimeException('Cleanup failed.', previous: $cancellation);
        }

        $failingHub = new Hub(ClientBuilder::create([
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
            'profile_session_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profiles_sample_rate' => 1.0,
            $callbackOption => static fn (): never => throw $cancellation,
            'transport' => $this->transport(),
        ])->getClient());
        $caught = null;

        try {
            $this->assertTrue($recorder->isRunning());

            try {
                $failingHub->startTransaction(new TransactionContext('second'));
                $this->fail('Expected the cancellation to propagate.');
            } catch (Throwable $exception) {
                $caught = $exception;
            }

            $this->assertSame($cancellation, $caught);
            $this->assertTrue($recorder->isRunning());
        } finally {
            $first->finish();
        }

        $this->assertFalse($recorder->isRunning());
    }

    /**
     * Provide profile startup callbacks that can fail after registering a continuous root.
     *
     * @return array<string, array{string, bool}>
     */
    public static function profileStartupFailureProvider(): array
    {
        return [
            'profiles_sampler' => ['profiles_sampler', false],
            'profiles_sampler with cleanup failure' => ['profiles_sampler', true],
            'profiler_factory' => ['profiler_factory', false],
            'profiler_factory with cleanup failure' => ['profiler_factory', true],
        ];
    }

    public function testThrowingContinuousProfilingCleanupPreservesOriginalCancellation(): void
    {
        $cancellation = new CanceledException('Canceled.');
        $loggerFailure = new RuntimeException('Logger failed.');
        $transport = Double::for(TransportInterface::class)->strict();
        $transport->expects('send')->throws(new RuntimeException('Chunk delivery failed.'));
        $transport->allows('close')->returns(new Result(ResultStatus::success()));
        $logger = Double::for(LoggerInterface::class)->strict();
        $logger->allows('debug');
        $logger->allows('info');
        $logger->allows('warning')->with(Argument::matches('/^The "zend\.exception_ignore_args" PHP setting is enabled/'));
        $logger->expects('error')->times(2)->throws(
            new RuntimeException('Client logger failed.'),
            $loggerFailure,
        );

        $globalHub = new Hub(ClientBuilder::create([
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
            'profile_session_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'logger' => $logger,
            'transport' => $transport,
        ])->getClient());
        SentrySdk::setCurrentHub($globalHub);

        $failingHub = new Hub(ClientBuilder::create([
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
            'profile_session_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profiles_sampler' => static function () use ($cancellation): never {
                $deadline = hrtime(true) + 100_000_000;
                while (hrtime(true) < $deadline);

                throw $cancellation;
            },
            'transport' => $this->transport(),
        ])->getClient());
        $recorder = Profiles::getInstance()->continuousProfiler();
        $caught = null;
        $runningAfterFailure = null;

        try {
            try {
                $failingHub->startTransaction(new TransactionContext('only-root'));
                $this->fail('Expected the cancellation and cleanup failure to propagate.');
            } catch (Throwable $exception) {
                $caught = $exception;
            }

            $runningAfterFailure = $recorder->isRunning();
        } finally {
            $recorder->stop();
        }

        $this->assertSame($loggerFailure, $caught);
        $this->assertSame($cancellation, $caught->getPrevious());
        $this->assertTrue(Coroutine::causedByCancellation($caught));
        $this->assertFalse($runningAfterFailure);
    }

    #[TestWith(['profiles_sampler'])]
    #[TestWith(['profiler_factory'])]
    public function testNonCancellationProfileStartupFailureRetainsContinuousProfilingRoot(string $callbackOption): void
    {
        $hub = $this->traceHub();
        $recorder = Profiles::getInstance()->continuousProfiler();
        $first = $hub->startTransaction(new TransactionContext('first'));
        $fallbackHub = new Hub(ClientBuilder::create([
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
            'profile_session_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'profiles_sample_rate' => $callbackOption === 'profiler_factory' ? 1.0 : null,
            $callbackOption => static fn (): never => throw new RuntimeException('Callback failed.'),
            'transport' => $this->transport(),
        ])->getClient());
        $second = null;

        try {
            $second = $fallbackHub->startTransaction(new TransactionContext('second'));
            $this->assertTrue($second->getSampled());
            $first->finish();
            $this->assertTrue($recorder->isRunning());
        } finally {
            $first->finish();
            $second?->finish();
        }

        $this->assertFalse($recorder->isRunning());
    }

    /**
     * Bind a Hub that profiles sampled root spans.
     */
    private function traceHub(): Hub
    {
        $hub = new Hub(ClientBuilder::create([
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
            'profile_session_sample_rate' => 1.0,
            'profile_lifecycle' => 'trace',
            'transport' => $this->transport(),
        ])->getClient());
        SentrySdk::setCurrentHub($hub);

        return $hub;
    }

    /**
     * Collect events without making network requests.
     */
    private function transport(): TransportInterface
    {
        $transport = Double::for(TransportInterface::class)->strict();
        $transport->allows('send')->resolves(function (Event $event): Result {
            $this->events[] = $event;

            return new Result(ResultStatus::success(), $event);
        });
        $transport->allows('close')->returns(new Result(ResultStatus::success()));

        return $transport;
    }
}
