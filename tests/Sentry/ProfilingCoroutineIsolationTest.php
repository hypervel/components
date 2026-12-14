<?php

declare(strict_types=1);

namespace Hypervel\Tests\Sentry;

use Closure;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Engine\Channel;
use Hypervel\Sentry\Profiling\TransactionSampler;
use Hypervel\Sentry\State\RuntimeContextBoundary;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use Sentry\Profiling\Profile;
use Sentry\Tracing\TransactionContext;
use WeakReference;

use function array_column;
use function array_map;
use function end;
use function gc_collect_cycles;
use function hrtime;
use function Hypervel\Coroutine\parallel;
use function in_array;

#[RequiresPhpExtension('excimer')]
class ProfilingCoroutineIsolationTest extends TestCase
{
    protected array $defaultSetupConfig = [
        'sentry.traces_sample_rate' => 1.0,
        'sentry.profiles_sample_rate' => 1.0,
    ];

    #[TestWith([false])]
    #[TestWith([true])]
    public function testTransactionProfileExcludesWorkFromAnotherRequest(bool $profileRequestB): void
    {
        $requestAStarted = new Channel(1);
        $requestBFinished = new Channel(1);

        parallel([
            function () use ($requestAStarted, $requestBFinished): void {
                $this->app->make(RuntimeContextBoundary::class)->start();
                $transaction = $this->getSentryHubFromContainer()->startTransaction(new TransactionContext('request-a'));

                try {
                    $this->requestAWork();
                    $requestAStarted->push(true);

                    // A remains profiled while it yields to B, just as when waiting for I/O.
                    $this->assertTrue($requestBFinished->pop(2.0));
                    $this->requestAWork();
                } finally {
                    $transaction->finish();
                }
            },
            function () use ($requestAStarted, $requestBFinished, $profileRequestB): void {
                try {
                    $this->assertTrue($requestAStarted->pop(2.0));
                    $this->app->make(RuntimeContextBoundary::class)->start();
                    $transaction = $profileRequestB
                        ? $this->getSentryHubFromContainer()->startTransaction(new TransactionContext('request-b'))
                        : null;
                    $this->requestBWork();
                    $transaction?->finish();
                } finally {
                    $requestBFinished->push(true);
                }
            },
        ]);

        $this->assertSentryTransactionCount($profileRequestB ? 2 : 1);
        if ($profileRequestB) {
            $other = $this->getCapturedSentryEvents()[0][0];
            $otherProfile = $other->getSdkMetadata('profile')->getFormattedData($other);
            $functions = array_column($otherProfile['profile']['frames'], 'function');
            $this->assertContains(self::class . '::requestBWork', $functions);
            $this->assertNotContains(self::class . '::requestAWork', $functions);
        }

        $event = $this->getLastSentryEvent();
        $this->assertNotNull($event);
        $this->assertSame('request-a', $event->getTransaction());

        $profile = $event->getSdkMetadata('profile');
        $this->assertInstanceOf(Profile::class, $profile);
        $payload = $profile->getFormattedData($event);
        $this->assertNotNull($payload);

        $functions = array_column($payload['profile']['frames'], 'function');

        $stacks = array_map(static fn (array $sample): array => $payload['profile']['stacks'][$sample['stack_id']], $payload['profile']['samples']);
        $this->assertNotEmpty($stacks[0]);
        $this->assertContains([], $stacks);
        $this->assertNotEmpty(end($stacks));
        $this->assertContains(self::class . '::requestAWork', $functions);
        $this->assertNotContains(
            self::class . '::requestBWork',
            $functions,
            'Request A\'s profile must not contain work performed by request B while A was suspended.',
        );
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testOnlyChildrenSharingTheRequestAreProfiled(bool $hasContext): void
    {
        if ($hasContext) {
            $this->app->make(RuntimeContextBoundary::class)->start();
        }

        $transaction = $this->getSentryHubFromContainer()->startTransaction(new TransactionContext('parent'));
        try {
            $this->requestAWork();
            Coroutine::create(fn () => $this->attachedChildWork());
            Coroutine::createOwned(fn () => $this->requestBWork(), static fn (Closure $run) => $run(), detached: true);
        } finally {
            $transaction->finish();
        }

        $event = $this->getLastSentryEvent();
        $payload = $event->getSdkMetadata('profile')->getFormattedData($event);
        $functions = array_column($payload['profile']['frames'], 'function');

        $this->assertSame($hasContext, in_array(self::class . '::attachedChildWork', $functions, true));
        $this->assertContains(self::class . '::requestAWork', $functions);
        $this->assertNotContains(self::class . '::requestBWork', $functions);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOverlappingTransactionsKeepTheirOwnStacks(bool $startWithContext): void
    {
        $hub = $this->getSentryHubFromContainer();
        if ($startWithContext) {
            $this->app->make(RuntimeContextBoundary::class)->start();
        }
        $outer = $hub->startTransaction(new TransactionContext('outer'));
        $this->app->make(RuntimeContextBoundary::class)->start();
        $inner = $hub->startTransaction(new TransactionContext('inner'));

        $this->requestAWork();
        Coroutine::create(fn () => $this->attachedChildWork());
        $inner->finish();
        $this->requestBWork();
        $outer->finish();

        [$innerEvent, $outerEvent] = array_column($this->getCapturedSentryEvents(), 0);
        $innerPayload = $innerEvent->getSdkMetadata('profile')->getFormattedData($innerEvent);
        $outerPayload = $outerEvent->getSdkMetadata('profile')->getFormattedData($outerEvent);
        $innerFunctions = array_column($innerPayload['profile']['frames'], 'function');
        $outerFunctions = array_column($outerPayload['profile']['frames'], 'function');
        $this->assertContains(self::class . '::requestAWork', $outerFunctions);
        $this->assertContains(self::class . '::requestAWork', $innerFunctions);
        $this->assertContains(self::class . '::attachedChildWork', $innerFunctions);
        $this->assertSame($startWithContext, in_array(self::class . '::attachedChildWork', $outerFunctions, true));
        $this->assertContains(self::class . '::requestBWork', $outerFunctions);
        $this->assertNotContains(self::class . '::requestBWork', $innerFunctions);
    }

    public function testAnUnfinishedTransactionReleasesItsProfilerWhenCollected(): void
    {
        $hub = $this->getSentryHubFromContainer();
        $sampler = $this->app->make(TransactionSampler::class);
        $native = new ReflectionProperty($sampler, 'profiler');
        $transaction = $hub->startTransaction(new TransactionContext('unfinished'));
        $profiler = WeakReference::create($transaction->getProfiler());
        $timer = WeakReference::create($native->getValue($sampler));
        $other = $hub->startTransaction(new TransactionContext('other'));
        $this->assertSame($timer->get(), $native->getValue($sampler));
        $other->finish();
        $this->assertNotNull($timer->get());

        unset($transaction);
        gc_collect_cycles();

        $this->assertNull($profiler->get());
        $this->assertNull($timer->get());

        $next = $hub->startTransaction(new TransactionContext('next'));
        $this->requestAWork();
        $next->finish();
        $event = $this->getLastSentryEvent();
        $this->assertNotNull($event->getSdkMetadata('profile')->getFormattedData($event));
    }

    /**
     * Run an identifiable stack in an attached child coroutine.
     */
    private function attachedChildWork(): void
    {
        $this->requestAWork();
    }

    /**
     * Keep request A running across several profiler ticks.
     */
    private function requestAWork(): void
    {
        $deadline = hrtime(true) + 100_000_000;

        while (hrtime(true) < $deadline);
    }

    /**
     * Keep request B running across several profiler ticks.
     */
    private function requestBWork(): void
    {
        $deadline = hrtime(true) + 100_000_000;

        while (hrtime(true) < $deadline);
    }
}
