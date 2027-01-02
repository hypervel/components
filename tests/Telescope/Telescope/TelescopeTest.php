<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Telescope;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Command;
use Hypervel\Console\Events\BeforeExecute;
use Hypervel\Console\Events\ScheduledTaskStarting;
use Hypervel\Console\Scheduling\Event;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Bus\Dispatcher;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher as EventDispatcher;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\Request;
use Hypervel\HttpServer\Events\RequestReceived;
use Hypervel\Log\Events\MessageLogged;
use Hypervel\Queue\Events\JobAttempted;
use Hypervel\Queue\Events\JobProcessing;
use Hypervel\Queue\Jobs\SyncJob;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Str;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\EntryUpdate;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Storage\EntryModel;
use Hypervel\Telescope\Telescope;
use Hypervel\Telescope\Watchers\QueryWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Telescope\FeatureTestCase;
use JMac\Testing\Double;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Console\Input\ArrayInput;
use Throwable;
use TypeError;

use function array_column;
use function count;
use function strlen;

#[WithConfig('telescope.watchers', [
    QueryWatcher::class => [
        'enabled' => true,
        'slow' => 0.9,
    ],
])]
class TelescopeTest extends FeatureTestCase
{
    protected int $count = 0;

    public function testCatchDispatchesMessageLoggedWhenListenedFor(): void
    {
        $loggedEvents = [];
        $this->app->make(EventDispatcher::class)->listen(
            MessageLogged::class,
            static function (MessageLogged $event) use (&$loggedEvents): void {
                $loggedEvents[] = $event;
            }
        );
        $exception = new RuntimeException('record me');

        Telescope::catch($exception, ['monitored']);

        $this->assertCount(1, $loggedEvents);
        $this->assertSame('error', $loggedEvents[0]->level);
        $this->assertSame('record me', $loggedEvents[0]->message);
        $this->assertSame($exception, $loggedEvents[0]->context['exception']);
        $this->assertSame(['monitored'], $loggedEvents[0]->context['telescope']);
    }

    public function testPassiveObserverDoesNotCauseCatchToDispatchMessageLogged(): void
    {
        $observedEvents = [];
        $events = $this->app->make(EventDispatcher::class);
        $events->forget(MessageLogged::class);
        $events->observe(
            MessageLogged::class,
            static function (MessageLogged $event) use (&$observedEvents): void {
                $observedEvents[] = $event;
            }
        );

        Telescope::catch(new RuntimeException('do not record'));

        $this->assertSame([], $observedEvents);
    }

    public function testRunAfterRecordingCallback(): void
    {
        Telescope::afterRecording(function (Telescope $telescope, IncomingEntry $entry) {
            ++$this->count;
        });

        EntryModel::count();
        EntryModel::count();

        $this->assertSame(2, $this->count);
    }

    public function testAfterRecordingCallbackCanStoreAndFlush(): void
    {
        Telescope::afterRecording(function (Telescope $telescope, IncomingEntry $entry) {
            if (count(Telescope::getEntriesQueue()) > 1) {
                $repository = $this->app->make(EntriesRepository::class);
                $telescope->store($repository);
            }
        });

        EntryModel::count();

        $this->assertCount(1, Telescope::getEntriesQueue());

        EntryModel::count();

        $this->assertCount(0, Telescope::getEntriesQueue());

        EntryModel::count();

        $this->assertCount(1, Telescope::getEntriesQueue());
    }

    public function testRecordingPreservesCancellationFromUserResolution(): void
    {
        $failure = new RuntimeException('User lookup cleanup failed.', previous: new CanceledException);
        $original = Auth::getFacadeRoot();
        Auth::shouldReceive('hasUser')->once()->andThrow($failure);
        $caught = null;

        try {
            Telescope::recordLog(IncomingEntry::make(['message' => 'entry']));
        } catch (Throwable $exception) {
            $caught = $exception;
        } finally {
            Auth::swap($original);
        }

        $this->assertSame($failure, $caught);
        $this->assertSame([], Telescope::getEntriesQueue());
    }

    public function testRecordingMergesEntryAndCallbackTagsByValue(): void
    {
        $entry = IncomingEntry::make([])->tags(['id' => '1'])->tags(['id' => '01']);
        Telescope::tag(static fn () => ['id' => '2']);
        Telescope::tag(static fn () => ['01', 'id' => '3']);

        Telescope::recordLog($entry);

        $this->assertSame(['1', '01', '2', '3'], $entry->tags);
    }

    public function testThrowingTagCallbackDoesNotPoisonLaterRecording(): void
    {
        Telescope::tag(fn () => throw new RuntimeException('tag failed'));

        try {
            Telescope::recordLog(IncomingEntry::make(['message' => 'first']));
            $this->fail('The tag callback exception was not propagated.');
        } catch (RuntimeException $exception) {
            $this->assertSame('tag failed', $exception->getMessage());
        }

        Telescope::$tagUsing = [];
        Telescope::recordLog(IncomingEntry::make(['message' => 'second']));

        $this->assertSame('second', Telescope::getEntriesQueue()[0]->content['message']);
    }

    public function testThrowingFilterCallbackDoesNotPoisonLaterRecording(): void
    {
        Telescope::filter(fn () => throw new RuntimeException('filter failed'));

        try {
            Telescope::recordLog(IncomingEntry::make(['message' => 'first']));
            $this->fail('The filter callback exception was not propagated.');
        } catch (RuntimeException $exception) {
            $this->assertSame('filter failed', $exception->getMessage());
        }

        Telescope::$filterUsing = [];
        Telescope::recordLog(IncomingEntry::make(['message' => 'second']));

        $this->assertSame('second', Telescope::getEntriesQueue()[0]->content['message']);
    }

    public function testThrowingAfterRecordingCallbackDoesNotPoisonLaterRecording(): void
    {
        Telescope::afterRecording(fn () => throw new RuntimeException('after recording failed'));

        try {
            Telescope::recordLog(IncomingEntry::make(['message' => 'first']));
            $this->fail('The after-recording callback exception was not propagated.');
        } catch (RuntimeException $exception) {
            $this->assertSame('after recording failed', $exception->getMessage());
        }

        Telescope::$afterRecordingHook = null;
        Telescope::recordLog(IncomingEntry::make(['message' => 'second']));

        $this->assertSame('second', Telescope::getEntriesQueue()[1]->content['message']);
    }

    public function testForkedRecordingChildOwnsItsQueueAndDeferredStore(): void
    {
        $storedBatches = [];
        $store = $this->fakeRecordingStore($storedBatches);

        Telescope::recordLog(IncomingEntry::make(['message' => 'parent']));

        $coroutineId = Coroutine::fork(function (): void {
            Telescope::recordLog(IncomingEntry::make(['message' => 'child']));
        });

        Coroutine::join([$coroutineId]);
        Telescope::store($store);

        $this->assertSame(['child'], array_column($storedBatches[0], 'message'));
        $this->assertSame(['parent'], array_column($storedBatches[1], 'message'));
        $this->assertNotNull($storedBatches[0][0]['batch_id']);
        $this->assertSame($storedBatches[0][0]['batch_id'], $storedBatches[1][0]['batch_id']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testForkWithOnlyAnUpdateStoresItAtExit(bool $defer): void
    {
        config()->set('telescope.defer', $defer);
        $stored = [];
        $store = Double::for(EntriesRepository::class)->strict();
        $store->expects('store');
        $store->expects('update')->resolves(static function (Collection $updates) use (&$stored): Collection {
            $stored = $updates->all();

            return new Collection;
        });
        (new ReflectionProperty(Telescope::class, 'store'))->setValue($store);
        $update = EntryUpdate::make((string) Str::orderedUuid(), EntryType::JOB, ['status' => 'processed']);

        $id = Coroutine::fork(static fn () => Telescope::recordUpdate($update));
        Coroutine::join([$id]);

        $this->assertSame([$update], $stored);
        $this->assertNotEmpty($update->changes['updated_batch_id']);
    }

    public function testBatchFiltersShareOneCollectionAndFlushBothQueuesWhenTheyThrow(): void
    {
        $seen = null;
        Telescope::filterBatch(static function (Collection $entries) use (&$seen): bool {
            $seen = $entries;

            return true;
        });
        Telescope::filterBatch(function (Collection $entries) use (&$seen): void {
            $this->assertSame($seen, $entries);

            throw new RuntimeException('batch filter failed');
        });
        Telescope::recordLog($entry = IncomingEntry::make(['message' => 'test']));
        Telescope::recordUpdate(EntryUpdate::make($entry->uuid, EntryType::LOG, []));

        $this->assertThrows(fn () => $this->terminateTelescope(), RuntimeException::class, 'batch filter failed');
        $this->assertSame([], Telescope::getEntriesQueue());
        $this->assertSame([], Telescope::getUpdatesQueue());
        $this->assertTrue(Telescope::isRecording());
    }

    public function testStorePropagatesCancellationThroughThrowingCleanup(): void
    {
        $failure = new RuntimeException('cleanup failed', previous: new CanceledException);
        Telescope::afterStoring(static fn () => throw $failure);
        Telescope::recordLog(IncomingEntry::make(['message' => 'test']));
        $caught = null;

        try {
            $this->terminateTelescope();
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $this->assertSame([], Telescope::getEntriesQueue());
    }

    public function testRunAfterStoreCallback(): void
    {
        $storedEntries = null;
        $storedBatchId = null;
        Telescope::afterStoring(function (array $entries, $batchId) use (&$storedEntries, &$storedBatchId) {
            $storedEntries = $entries;
            $storedBatchId = $batchId;

            $this->count += count($entries);
        });

        EntryModel::count();

        EntryModel::count();

        $this->assertSame(0, $this->count);

        $repository = $this->app->make(EntriesRepository::class);
        Telescope::store($repository);

        $this->assertSame(2, $this->count);
        $this->assertCount(2, $storedEntries);
        $this->assertSame(36, strlen($storedBatchId));
        $this->assertInstanceOf(IncomingEntry::class, $storedEntries[0]);
    }

    public function testAllAfterStoringHooksRunAfterVoidAndFalseReturns(): void
    {
        $calls = [];

        Telescope::afterStoring(function () use (&$calls): void {
            $calls[] = 'void';
        });
        Telescope::afterStoring(function () use (&$calls): false {
            $calls[] = 'false';

            return false;
        });
        Telescope::afterStoring(function () use (&$calls): void {
            $calls[] = 'last';
        });

        EntryModel::count();
        Telescope::store($this->app->make(EntriesRepository::class));

        $this->assertSame(['void', 'false', 'last'], $calls);
    }

    public function testThrowingAfterStoringHookIsReportedAndStopsLaterHooks(): void
    {
        $failure = new RuntimeException('after storing failed');
        $reported = null;
        $laterHookRan = false;

        $this->app->make(ExceptionHandler::class)->reportable(function (RuntimeException $exception) use (&$reported): void {
            $reported = $exception;
        });
        Telescope::afterStoring(fn () => throw $failure);
        Telescope::afterStoring(function () use (&$laterHookRan): void {
            $laterHookRan = true;
        });

        EntryModel::count();
        Telescope::store($this->app->make(EntriesRepository::class));

        $this->assertSame($failure, $reported);
        $this->assertFalse($laterHookRan);
    }

    public function testDontStartRecordingWhenDispatchingJobSynchronously(): void
    {
        Telescope::stopRecording();

        $this->assertFalse(Telescope::isRecording());

        $this->app->make(Dispatcher::class)->dispatch(
            new MySyncJob('Awesome Laravel')
        );

        $this->assertFalse(Telescope::isRecording());
    }

    public function testOnlyTheOwningAttemptFinishesRecordingEvenWhenItWillRetry(): void
    {
        Telescope::stopRecording();
        $events = $this->app->make(EventDispatcher::class);
        $payload = '{"job":"Example","data":{}}';
        $job = new SyncJob($this->app, $payload, 'background', 'default', runsInline: false);
        $events->dispatch(new JobProcessing('background', $job));
        Telescope::recordLog($entry = IncomingEntry::make(['message' => 'retry']));
        $inline = new SyncJob($this->app, $payload, 'custom', 'default');
        $events->dispatch(new JobProcessing('custom', $inline));
        $events->dispatch(new JobAttempted('custom', $inline));
        $this->assertTrue(Telescope::isRecording());
        $this->assertFalse(EntryModel::query()->where('uuid', $entry->uuid)->exists());

        $events->dispatch(new JobAttempted('background', $job, new RuntimeException));
        $this->assertFalse(Telescope::isRecording());
        $this->assertSame(1, EntryModel::query()->where('uuid', $entry->uuid)->count());
    }

    public function testCanceledJobLeavesStorageToCoroutineExit(): void
    {
        $earlier = IncomingEntry::make(['message' => 'earlier']);
        $entry = IncomingEntry::make(['message' => 'canceled']);
        $batches = [];
        Telescope::afterStoring(static function (array $entries) use (&$batches): void {
            $batches[] = array_column($entries, 'uuid');
        });
        $afterAttempt = null;
        $id = Coroutine::fork(function () use ($entry, $earlier, &$afterAttempt, &$batches): void {
            Telescope::recordLog($earlier);
            Telescope::stopRecording();
            $events = $this->app->make(EventDispatcher::class);
            $job = new SyncJob($this->app, '{"job":"Example","data":{}}', 'deferred', 'default', runsInline: false);
            $events->dispatch(new JobProcessing('deferred', $job));
            Telescope::recordLog($entry);
            $events->dispatch(new JobAttempted('deferred', $job, new CanceledException, canceled: true));
            $afterAttempt = [Telescope::isRecording(), $batches];
        });
        Coroutine::join([$id]);

        $this->assertSame([false, []], $afterAttempt);
        $this->assertSame([[$earlier->uuid, $entry->uuid]], $batches);
    }

    public function testFlushStateClearsShouldListenCallback(): void
    {
        Telescope::shouldListenUsing(fn () => false);

        $this->assertFalse(Telescope::shouldListen());

        Telescope::flushState();

        $this->assertTrue(Telescope::shouldListen());
    }

    #[TestWith([RuntimeException::class])]
    #[TestWith([TypeError::class])]
    public function testRecordingContinuesWhenThePauseStoreCannotBeBuilt(string $failure): void
    {
        Telescope::stopRecording();
        $cache = Double::for(new CacheManager($this->app))->passthru();
        $cache->expects('coordinationStore')->times(2)->throws(new $failure('Cache unavailable.'));

        Telescope::startRecording($cache);

        $this->assertTrue(Telescope::scriptVariables($cache)['recording']);
        $this->assertTrue(Telescope::isRecording());
    }

    public function testStartingRecordingPreservesCacheCancellation(): void
    {
        Telescope::stopRecording();
        $failure = new RuntimeException('Pause lookup cleanup failed.', previous: new CanceledException);
        $repository = Double::for(CacheRepository::class)->strict();
        $repository->expects('boolean')->with('telescope:pause-recording', false)->throws($failure);
        $cache = Double::for(new CacheManager($this->app))->passthru();
        $cache->expects('coordinationStore')->returns($repository);
        $caught = null;

        try {
            Telescope::startRecording($cache);
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
        $this->assertFalse(Telescope::isRecording());
    }

    public function testResolvedCommandStartsRecording(): void
    {
        Telescope::stopRecording();

        $this->app->make(EventDispatcher::class)
            ->dispatch(new BeforeExecute(new RecordingStateCommand('telescope:test-command'), new ArrayInput([])));

        $this->assertTrue(Telescope::isRecording());
    }

    #[DataProvider('ignoredCommandProvider')]
    public function testResolvedIgnoredCommandDoesNotStartRecording(string $command): void
    {
        Telescope::stopRecording();

        $this->app->make(EventDispatcher::class)
            ->dispatch(new BeforeExecute(new RecordingStateCommand($command), new ArrayInput([])));

        $this->assertFalse(Telescope::isRecording());
    }

    public static function ignoredCommandProvider(): array
    {
        return [
            ['package:discover'],
            ['watch'],
            ['telescope:list'],
            ['telescope:show'],
        ];
    }

    public function testResolvedConfiguredIgnoredCommandDoesNotStartRecording(): void
    {
        config()->set('telescope.ignore_commands', ['custom:ignored']);
        Telescope::stopRecording();

        $this->app->make(EventDispatcher::class)
            ->dispatch(new BeforeExecute(new RecordingStateCommand('custom:ignored'), new ArrayInput([])));

        $this->assertFalse(Telescope::isRecording());
    }

    public function testOmittedRequestAndCommandFiltersUseEmptyLists(): void
    {
        $config = config()->array('telescope');
        unset($config['only_paths'], $config['ignore_paths'], $config['ignore_commands']);
        config()->set('telescope', $config);

        Telescope::stopRecording();
        $request = RequestContext::set(Request::create('/recordable'));
        $this->app->make(EventDispatcher::class)
            ->dispatch(new RequestReceived($request));

        $this->assertTrue(Telescope::isRecording());

        Telescope::stopRecording();
        $this->app->make(EventDispatcher::class)
            ->dispatch(new BeforeExecute(new RecordingStateCommand('custom:command'), new ArrayInput([])));

        $this->assertTrue(Telescope::isRecording());
    }

    public function testSchedulerDaemonDoesNotStartRecording(): void
    {
        Telescope::stopRecording();

        $this->app->make(EventDispatcher::class)
            ->dispatch(new BeforeExecute(new RecordingStateCommand('schedule:run'), new ArrayInput([])));

        $this->assertFalse(Telescope::isRecording());

        Telescope::recordCache(IncomingEntry::make(['key' => 'scheduler-cache-read']));

        $this->assertSame([], Telescope::getEntriesQueue());
    }

    public function testScheduledTaskStartsRecordingWhenSchedulerIsApproved(): void
    {
        Telescope::stopRecording();

        $this->app->make(EventDispatcher::class)
            ->dispatch(new ScheduledTaskStarting(Double::for(Event::class)->strict()));

        $this->assertTrue(Telescope::isRecording());
    }

    public function testConfiguredIgnoredSchedulerDoesNotStartTaskRecording(): void
    {
        config()->set('telescope.ignore_commands', ['schedule:run']);
        Telescope::stopRecording();

        $this->app->make(EventDispatcher::class)
            ->dispatch(new ScheduledTaskStarting(Double::for(Event::class)->strict()));

        $this->assertFalse(Telescope::isRecording());
    }
}

class RecordingStateCommand extends Command
{
    public function __construct(string $command)
    {
        $this->signature = $command;

        parent::__construct();
    }

    public function handle(): void
    {
    }
}

class MySyncJob implements ShouldQueue
{
    public $connection = 'sync';

    private $payload;

    public function __construct($payload)
    {
        $this->payload = $payload;
    }

    public function handle()
    {
    }
}
