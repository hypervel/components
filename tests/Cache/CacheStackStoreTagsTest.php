<?php

declare(strict_types=1);

namespace Hypervel\Tests\Cache;

use __PHP_Incomplete_Class;
use Hypervel\Cache\ArrayStore;
use Hypervel\Cache\Events\CacheFlushFailed;
use Hypervel\Cache\Events\CacheFlushing;
use Hypervel\Cache\Events\CacheHit;
use Hypervel\Cache\Events\CacheMissed;
use Hypervel\Cache\Events\ForgettingKey;
use Hypervel\Cache\Events\KeyForgetFailed;
use Hypervel\Cache\Events\KeyRetrievalFailed;
use Hypervel\Cache\Events\KeyWriteFailed;
use Hypervel\Cache\Events\KeyWritten;
use Hypervel\Cache\Events\RetrievingKey;
use Hypervel\Cache\Events\WritingKey;
use Hypervel\Cache\Exceptions\NotSupportedException;
use Hypervel\Cache\Repository;
use Hypervel\Cache\StackLayer;
use Hypervel\Cache\StackStore;
use Hypervel\Cache\WorkerArrayStore;
use Hypervel\Contracts\Cache\Store;
use Hypervel\Contracts\Cache\TaggableStore;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\Cache\Fixtures\ExpectsReportedFailure;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\DoubleInterface;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_keys;
use function array_map;
use function array_values;
use function in_array;
use function serialize;
use function unserialize;

class CacheStackStoreTagsTest extends TestCase
{
    use ExpectsReportedFailure;
    use VerifiesDoubles;

    public function testOnlyContiguousIndexedLayersWithBoundedLocalCopiesCanInvalidateTags(): void
    {
        $plain = Double::for(Store::class)->strict();
        $worker = new WorkerArrayStore;
        $indexed = new ArrayStore;
        $nested = new StackStore([$worker]);
        foreach ([
            [$indexed],
            [new StackLayer($plain, 1), $indexed],
            [new StackLayer($worker, 1), $indexed],
            [new StackLayer($nested, 1), $indexed, new ArrayStore],
        ] as $layers) {
            $this->assertTrue((new StackStore($layers))->supportsTags());
        }

        foreach ([
            [$plain],
            [$indexed, $plain],
            [$plain, $indexed],
            [$worker, $indexed],
            [$nested, $indexed],
            [$indexed, new StackLayer($plain, 1), new ArrayStore],
        ] as $layers) {
            $this->assertFalse((new StackStore($layers))->supportsTags());
        }

        $this->expectException(NotSupportedException::class);
        $this->expectExceptionMessage('Stack layer [1]');
        (new StackStore(['memory' => $indexed, 'disk' => $plain]))->invalidateTags(['tag']);
    }

    public function testCompositionIsCheckedOnce(): void
    {
        $store = Double::for(TaggableStore::class)->strict();
        $store->expects('supportsTags')->returns(true);
        $store->expects('invalidateTags')->with(['tag'])->returns(true);
        $stack = new StackStore([$store]);
        $this->assertTrue($stack->supportsTags());
        $this->assertTrue($stack->invalidateTags(['tag']));
    }

    #[TestWith([null])]
    #[TestWith([60])]
    public function testWritesCapPlainAndIndexedLayersAndInvalidateOnlyIndexedCopies(?int $seconds): void
    {
        $plain = Double::for(Store::class)->strict();
        $plain->expects('put')->with('key', Argument::type('array'), 3)->returns(true);
        $middle = new WorkerArrayStore;
        $bottom = new ArrayStore;
        $cache = new Repository(new StackStore([new StackLayer($plain, 3), new StackLayer($middle, 4), $bottom]));
        CarbonImmutable::setTestNow($now = CarbonImmutable::now());
        $cache->put('key', 'value', $seconds, tags: ['tag']);
        $this->assertSame('value', $middle->get('key')['value']);
        CarbonImmutable::setTestNow($now->addSeconds(4));
        $this->assertNull($middle->get('key'));
        $this->assertSame('value', $bottom->get('key')['value']);
        $cache->invalidateTags(['tag']);
        $this->assertNull($bottom->get('key'));
    }

    public function testBackfillCarriesEachTagSetThroughSingleBatchAndPermanentWrites(): void
    {
        $top = new ArrayStore;
        $bottom = new ArrayStore;
        $writer = new Repository(new StackStore([$bottom]));
        $cache = new Repository(new StackStore([$top, $bottom]));
        CarbonImmutable::setTestNow(CarbonImmutable::now());

        $writer->putMany(['one' => 1, 'two' => 2], 60, tags: ['a', 'b']);
        $writer->put('three', 3, 60, tags: ['a,b']);
        $writer->put('four', 4, null, tags: ['b']);
        $writer->put('five', 5, null, tags: ['other']);
        $this->assertSame([1, 2, 3, 4], array_values($cache->getMany(['one', 'two', 'three', 'four'])));
        $this->assertSame(5, $cache->get('five'));
        $this->assertSame(5, $top->get('five')['value']);
        $this->assertSame(['a', 'b'], $top->get('one')['tags']);
        $cache->invalidateTags(['b', 'other']);
        foreach ([$top, $bottom] as $layer) {
            $this->assertSame(['three'], array_keys($layer->all()));
        }
    }

    public function testNonIndexingStackSharingTheBottomSkipsBackfillOfTaggedRecords(): void
    {
        $top = new WorkerArrayStore;
        $bottom = new ArrayStore;
        $cache = new Repository(new StackStore([$top, $bottom]));
        $writer = new Repository(new StackStore([$bottom]));
        $writer->putMany(['one' => 1, 'two' => 2], null, tags: ['a']);
        $writer->put('plain', 3, null);

        $this->assertSame(1, $cache->get('one'));
        $this->assertSame(['two' => 2, 'plain' => 3], $cache->getMany(['two', 'plain']));
        $this->assertSame(['plain'], array_keys($top->all()));
        $writer->invalidateTags(['a']);
        $this->assertNull($cache->get('one'));
        $this->assertNull($cache->get('two'));
    }

    public function testReadingAfterATaggedAddBackfillsTheWinningTags(): void
    {
        $top = new ArrayStore;
        $bottom = new ArrayStore;
        $stack = new StackStore([$top, $bottom]);
        $cache = new Repository($stack);
        $this->assertTrue($cache->add('key', 'winner', null, tags: ['original']));
        $this->assertNull($top->get('key'));
        $this->assertSame('winner', $cache->get('key'));
        $this->assertFalse($cache->add('key', 'loser', 60, tags: ['new']));
        $cache->invalidateTags(['new']);
        $this->assertSame('winner', $top->get('key')['value']);
        $cache->invalidateTags(['original']);
        $this->assertNull($top->get('key'));
        $this->assertNull($bottom->get('key'));
    }

    public function testRememberUsesPlainReadsAndLabelsOnlyWrites(): void
    {
        $events = [];
        $cache = new Repository(new StackStore([new ArrayStore]), ['store' => 'stack']);
        $cache->setEventDispatcher($this->capturingDispatcher($events));
        $this->assertSame('computed', $cache->remember(StackTaggedCacheKey::Zero, 60, fn () => 'computed', tags: ['tag']));
        $this->assertSame('computed', $cache->remember('0', 60, fn () => self::fail(), tags: ['other']));
        $this->assertSame([RetrievingKey::class, CacheMissed::class, WritingKey::class, KeyWritten::class, RetrievingKey::class, CacheHit::class], array_map(get_class(...), $events));
        foreach ($events as $event) {
            $this->assertSame('0', $event->key);
            $this->assertSame('stack', $event->storeName);
            $this->assertSame($event instanceof WritingKey || $event instanceof KeyWritten ? ['tag'] : [], $event->tags);
        }
        $cache->invalidateTags(['other']);
        $this->assertSame('computed', $cache->get('0'));
    }

    public function testIncompleteClassHandlerRunsBeforeTheHitEvent(): void
    {
        $events = [];
        $bottom = new ArrayStore;
        $bottom->forever('key', ['value' => unserialize(serialize(new stdClass), ['allowed_classes' => false])]);
        $cache = new Repository(new StackStore([$bottom]));
        $cache->setEventDispatcher($this->capturingDispatcher($events));
        Repository::handleUnserializableClassUsing(function ($key, $class) use (&$events): void {
            $events[] = [$key, $class];
        });

        $this->assertInstanceOf(__PHP_Incomplete_Class::class, $cache->remember('key', 60, fn () => self::fail(), tags: ['tag']));
        $this->assertInstanceOf(RetrievingKey::class, $events[0]);
        $this->assertSame(['key', 'stdClass'], $events[1]);
        $this->assertInstanceOf(CacheHit::class, $events[2]);
    }

    public function testWriteRefusalRollsBackEarlierLayersAndEmitsFailure(): void
    {
        $top = new ArrayStore;
        $bottom = $this->indexedStore();
        $bottom->expects('put')->with('key', Argument::type('array'), 60, ['tag'])->returns(false);
        $cache = new Repository(new StackStore([$top, $bottom]), ['store' => 'stack']);
        $events = [];
        $cache->setEventDispatcher($this->capturingDispatcher($events));
        $this->assertFalse($cache->tryPut('key', 'value', 60, tags: ['tag']));
        $this->assertNull($top->get('key'));
        $this->assertSame([WritingKey::class, KeyWriteFailed::class], array_map(get_class(...), $events));
        foreach ($events as $event) {
            $this->assertSame('stack', $event->storeName);
            $this->assertSame('key', $event->key);
            $this->assertSame(['tag'], $event->tags);
        }
    }

    #[DataProvider('operationFailures')]
    public function testStackFailuresAndCancellation(string $operation, Throwable $failure, bool $canceled): void
    {
        $first = $this->indexedStore();
        $second = $this->indexedStore();
        $events = [];
        $layers = match ($operation) {
            'forget', 'invalidateTags' => [$second, $first],
            default => [$first, $second],
        };
        $cache = new Repository(new StackStore($layers), ['store' => 'stack']);
        $cache->setEventDispatcher($this->capturingDispatcher($events));
        $seconds = $operation === 'permanent' ? null : 60;
        [$started, $failed] = match ($operation) {
            'get' => [RetrievingKey::class, KeyRetrievalFailed::class],
            'forget' => [ForgettingKey::class, KeyForgetFailed::class],
            'invalidateTags' => [CacheFlushing::class, CacheFlushFailed::class],
            default => [WritingKey::class, KeyWriteFailed::class],
        };

        if ($operation === 'put' || $operation === 'permanent') {
            $first->expects('put')->returns(true);
            $second->expects('put')->with('key', Argument::type('array'), $seconds, ['tag'])->throws($failure);
            $first->expects('forget')->with('key')->returns(true);
            $second->expects('forget')->with('key')->returns(true);
        } else {
            $first->expects($operation)->throws($failure);
            if (! $canceled && $operation !== 'get') {
                $second->expects($operation)->throws($this->expectReportedFailure('second failure'));
            }
        }

        try {
            match ($operation) {
                'get' => $cache->remember('key', 60, fn () => self::fail(), tags: ['tag']),
                'forget' => $cache->put('key', 'value', 0, tags: ['tag']),
                'invalidateTags' => $cache->invalidateTags(['tag']),
                default => $cache->put('key', 'value', $seconds, tags: ['tag']),
            };
            $this->fail('Expected the operation to throw.');
        } catch (Throwable $caught) {
            $this->assertSame($failure, $caught);
        }

        $this->assertSame($canceled ? [$started] : [$started, $failed], array_map(get_class(...), $events));
        if (! $canceled) {
            $this->assertSame($failure, $events[1]->exception);
            $this->assertSame(in_array($operation, ['get', 'forget'], true) ? [] : ['tag'], $events[1]->tags);
            if ($events[1] instanceof KeyWriteFailed) {
                $this->assertSame($seconds, $events[1]->seconds);
            }
        }
    }

    public static function operationFailures(): iterable
    {
        foreach (['get', 'put', 'permanent', 'forget', 'invalidateTags'] as $method) {
            yield $method => [$method, new RuntimeException('failed'), false];
            yield $method . ' canceled' => [$method, new CanceledException, true];
            yield $method . ' canceled during cleanup' => [$method, new RuntimeException('cleanup failed', previous: new CanceledException), true];
        }
    }

    public function testAReadDuringBottomInvalidationCannotRefillAClearedUpperLayer(): void
    {
        $top = new WorkerArrayStore;
        $bottom = $this->indexedStore();
        $store = new StackStore([new StackLayer($top, 60), $bottom]);
        $record = ['value' => 'old', 'tags' => ['tag']];
        $top->put('key', $record, 60, ['tag']);
        $bottom->allows('get')->with('key')->returns($record);
        $bottom->expects('invalidateTags')->with(['tag'])->resolves(static function () use ($store): bool {
            $store->get('key');

            return true;
        });

        $this->assertTrue($store->invalidateTags(['tag']));
        $this->assertNull($top->get('key'));
    }

    public function testInvalidationVisitsEveryIndexedLayerOnRefusal(): void
    {
        $plain = Double::for(Store::class)->strict();
        $first = $this->indexedStore();
        $second = $this->indexedStore();
        $first->expects('invalidateTags')->with(['tag'])->returns(false);
        $second->expects('invalidateTags')->with(['tag'])->returns(true);
        $cache = new Repository(new StackStore([new StackLayer($plain, 2), $second, $first]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('rejected invalidateTags()');
        $cache->invalidateTags(['tag']);
    }

    private function indexedStore(): TaggableStore&DoubleInterface
    {
        $store = Double::for(TaggableStore::class)->strict();
        $store->allows('supportsTags')->returns(true);

        return $store;
    }

    /**
     * Create a dispatcher that records emitted events.
     */
    private function capturingDispatcher(array &$captured): Dispatcher&DoubleInterface
    {
        $events = Double::for(Dispatcher::class)->strict();
        $events->allows('hasListeners')->returns(true);
        $events->allows('dispatch')
            ->resolves(function (object $event) use (&$captured): void {
                $captured[] = $event;
            });

        return $events;
    }
}

enum StackTaggedCacheKey: int
{
    case Zero = 0;
}
