<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Closure;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Redis\Factory as RedisFactory;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Pool\PoolManager;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Integrations\Tenancy\TenantScoutIndexPurger;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ActivateTenant;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Actions\PurgeTenant;
use Hypervel\Tenancy\Cache\TenantAccessCache;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\CleansDiscardedImports;
use Hypervel\Tenancy\Contracts\ResumableTenantExternalStateCleaner;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Contracts\TenantArchiveParticipant;
use Hypervel\Tenancy\Contracts\TenantCacheInvalidator;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\Archive\TenantArchiveResult;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicy;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\PurgeStrategy;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\TenantArchived;
use Hypervel\Tenancy\Events\TenantEarlyPurgeAuthorized;
use Hypervel\Tenancy\Events\TenantPurged;
use Hypervel\Tenancy\Events\TenantPurging;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Exceptions\TenantLifecycleException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Models\TenantPurgeRecord;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantExternalStateCleanupResult;
use Hypervel\Tenancy\TenantRepository;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

use function count;
use function str_repeat;
use function strtolower;

#[WithConfig('database.default', 'testing')]
class TenantPurgerTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;

    /**
     * Configure bounded purge deliveries.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make(Repository::class)->set([
            'tenancy.data_operations.chunk_size' => 1,
            'tenancy.data_operations.chunks_per_delivery' => 1,
        ]);
    }

    /**
     * Assert external cleanup is bounded, repeatable, and tenant scoped.
     */
    public function testRunsExternalStateCleanersBeforeDestructiveStages(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $other = $this->createTenant(TenantStatus::Active);
        $domain = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn (): TenantDomain => TenantDomain::create([
                'domain' => 'acme.example.com',
                'type' => 'app',
                'is_primary' => false,
            ]),
        );
        $this->app->make(TenancyManager::class)->forTenant(
            $other,
            fn (): TenantDomain => TenantDomain::create([
                'domain' => 'other.example.com',
                'type' => 'app',
                'is_primary' => false,
            ]),
        );

        $tenancy = $this->app->make(TenancyManager::class);
        $cleaner = Double::for(TenantExternalStateCleaner::class)->strict();
        $cleaner->expects('validate')->times(2);
        $cleaner->expects('clean')
            ->ordered()
            ->with(Argument::satisfies(fn (Tenant $candidate): bool => $candidate->is($tenant)))
            ->resolves(function () use ($tenancy, $tenant, $domain): TenantExternalStateCleanupResult {
                $this->assertFalse($tenancy->isBypassed());
                $this->assertSame($tenant->getTenantKey(), $tenancy->tenantKey());
                $this->assertSame(1, TenantDomain::query()->count());

                $domain->domain = 'changed.example.com';
                $domain->save();

                return TenantExternalStateCleanupResult::incomplete();
            });
        $cleaner->expects('clean')
            ->ordered()
            ->returns(TenantExternalStateCleanupResult::complete());
        $this->app->instance('test.external-state-cleaner', $cleaner);
        $this->app->tag(
            'test.external-state-cleaner',
            TenantExternalStateCleaner::TAG,
        );

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->allows('deleteExternalState');
        $purging = 0;
        $this->app->make(Dispatcher::class)->listen(
            TenantPurging::class,
            static function () use (&$purging): void {
                ++$purging;
            },
        );
        $purger = $this->purger($externalState);
        $operationUuid = (string) Str::uuid7();

        $first = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        $this->assertFalse($first->completed);
        $this->assertFalse($first->initialStageCompleted);
        $this->assertNull($first->blockedBy);
        $this->assertSame(0, $purging);
        $this->assertNull($tenancy->tenantKey());
        $this->assertFalse($tenancy->isBypassed());
        $this->assertSame(
            'changed.example.com',
            DB::table('tenant_domains')
                ->where('id', $domain->id)
                ->value('domain'),
        );

        $second = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        $this->assertTrue($second->initialStageCompleted);
        $this->assertSame(1, $purging);
        $this->assertNotNull(Tenant::query()->find($other->getTenantKey()));
    }

    /**
     * Assert every pending cleaner advances once per pass and completed classes checkpoint durably.
     */
    #[DataProvider('unfinishedCleanupResults')]
    public function testAdvancesPendingCleanersInOneBoundedPassAndCheckpointsCompletedClasses(
        TenantExternalStateCleanupResult $cleanupResult,
    ): void {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $steps = [];
        $first = new FirstRecordingExternalStateCleaner(
            [
                static function () use (&$steps, $cleanupResult): TenantExternalStateCleanupResult {
                    $steps[] = 'first.clean.1';

                    return $cleanupResult;
                },
                static function () use (&$steps): TenantExternalStateCleanupResult {
                    $steps[] = 'first.clean.2';

                    return TenantExternalStateCleanupResult::complete();
                },
            ],
            static function () use (&$steps): void {
                $steps[] = 'first.validate';
            },
        );
        $second = new SecondRecordingExternalStateCleaner(
            [
                static function () use (&$steps): TenantExternalStateCleanupResult {
                    $steps[] = 'second.clean.1';

                    return TenantExternalStateCleanupResult::complete();
                },
            ],
            static function () use (&$steps): void {
                $steps[] = 'second.validate';
            },
        );
        $this->app->instance('test.first-cleaner', $first);
        $this->app->instance('test.second-cleaner', $second);
        $this->app->tag('test.first-cleaner', TenantExternalStateCleaner::TAG);
        $this->app->tag('test.second-cleaner', TenantExternalStateCleaner::TAG);

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles')->never();
        $externalState->expects('deleteExternalState')->never();

        $operationUuid = (string) Str::uuid7();
        $firstPass = $this->purger($externalState)->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        $this->assertFalse($firstPass->completed);
        $this->assertFalse($firstPass->initialStageCompleted);
        $this->assertSame(
            $cleanupResult->blocked ? FirstRecordingExternalStateCleaner::class : null,
            $firstPass->blockedBy,
        );
        $this->assertSame(
            [SecondRecordingExternalStateCleaner::class => true],
            TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
        );
        $this->assertSame([
            'first.validate',
            'second.validate',
            'first.clean.1',
            'second.clean.1',
        ], $steps);

        $externalStateAfter = Double::for(TenantExternalStatePurger::class)->strict();
        $externalStateAfter->expects('deleteFiles');
        $externalStateAfter->expects('deleteExternalState');

        $secondPass = $this->purger($externalStateAfter)->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        $this->assertTrue($secondPass->completed);
        $this->assertTrue($secondPass->initialStageCompleted);
        $this->assertSame(
            [
                SecondRecordingExternalStateCleaner::class => true,
                FirstRecordingExternalStateCleaner::class => true,
            ],
            TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
        );
        $this->assertSame(1, $second->cleanCalls);
        $this->assertSame(2, $first->cleanCalls);
    }

    /**
     * Provide every unfinished external-state cleanup result.
     *
     * @return iterable<string, array{TenantExternalStateCleanupResult}>
     */
    public static function unfinishedCleanupResults(): iterable
    {
        yield 'progressed' => [TenantExternalStateCleanupResult::incomplete()];
        yield 'blocked' => [TenantExternalStateCleanupResult::blocked()];
    }

    /**
     * Assert registration order does not replay completed Scout cleanup across continuation, duplicate delivery, or resume.
     */
    #[DataProvider('cleanerOrders')]
    public function testCleanerOrderAndDuplicateDeliveriesSkipCompletedCleaners(bool $scoutFirst): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $engine = Double::for(MeilisearchEngine::class)->strict();
        $engine->expects('deleteByFilter')->times(1);
        PurgerTestScoutModel::$engine = $engine;
        config()->set('scout.prefix', '');
        config()->set('scout.tenancy.models', [
            PurgerTestScoutModel::class => [],
        ]);

        try {
            $scout = $this->app->make(TenantScoutIndexPurger::class);
            $multiPass = new FirstRecordingExternalStateCleaner([
                static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::incomplete(),
                static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::incomplete(),
                static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::complete(),
            ]);

            $this->app->instance('test.scout-cleaner', $scout);
            $this->app->instance('test.multipass-cleaner', $multiPass);

            if ($scoutFirst) {
                $this->app->tag('test.scout-cleaner', TenantExternalStateCleaner::TAG);
                $this->app->tag('test.multipass-cleaner', TenantExternalStateCleaner::TAG);
            } else {
                $this->app->tag('test.multipass-cleaner', TenantExternalStateCleaner::TAG);
                $this->app->tag('test.scout-cleaner', TenantExternalStateCleaner::TAG);
            }

            $operationUuid = (string) Str::uuid7();
            $blockedExternal = Double::for(TenantExternalStatePurger::class)->strict();
            $blockedExternal->expects('deleteFiles')->never();
            $blockedExternal->expects('deleteExternalState')->never();

            $pass1 = $this->purger($blockedExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
            $this->assertFalse($pass1->initialStageCompleted);
            $this->assertSame(
                [TenantScoutIndexPurger::class => true],
                TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
            );
            $this->assertSame(1, $multiPass->cleanCalls);

            // Duplicate delivery / manual resume with the same operation UUID skips the completed Scout cleaner.
            $pass2 = $this->purger($blockedExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
            $this->assertFalse($pass2->initialStageCompleted);
            $this->assertSame(2, $multiPass->cleanCalls);

            $completingExternal = Double::for(TenantExternalStatePurger::class)->strict();
            $completingExternal->expects('deleteFiles');
            $completingExternal->expects('deleteExternalState');

            $pass3 = $this->purger($completingExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
            $this->assertTrue($pass3->completed);
            $this->assertTrue($pass3->initialStageCompleted);
            $this->assertSame(3, $multiPass->cleanCalls);
        } finally {
            PurgerTestScoutModel::$engine = null;
        }
    }

    /**
     * Provide both cleaner registration orders.
     *
     * @return iterable<string, array{bool}>
     */
    public static function cleanerOrders(): iterable
    {
        yield 'scout first' => [true];
        yield 'scout second' => [false];
    }

    /**
     * Assert later external-state cleaners modifying searchable tenant models do not re-sync Scout after index purge.
     */
    public function testExternalStateCleanerModelMutationsSuppressScoutSyncAfterIndexPurge(): void
    {
        Schema::create('purger_test_scout_models', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->string('name');
            $table->timestamps();
        });

        $this->app->register(ScoutServiceProvider::class);

        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenancy = $this->app->make(TenancyManager::class);
        $engine = Double::for(MeilisearchEngine::class)->strict();
        $engine->expects('runUpdate')->times(1);
        $engine->expects('deleteByFilter')->times(1);
        PurgerTestScoutModel::$engine = $engine;
        config()->set('scout.prefix', '');
        config()->set('scout.queue.enabled', false);
        config()->set('scout.tenancy.models', [
            PurgerTestScoutModel::class => [],
        ]);

        try {
            $model = $tenancy->forTenant($tenant, static function (): PurgerTestScoutModel {
                $record = new PurgerTestScoutModel;
                $record->name = 'before-purge';
                $record->save();

                return $record;
            });

            $multiPass = new FirstRecordingExternalStateCleaner([
                static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::incomplete(),
                static function () use ($model): TenantExternalStateCleanupResult {
                    $record = PurgerTestScoutModel::query()->findOrFail($model->id);
                    $record->name = 'updated-during-cleanup';
                    $record->save();
                    $record->delete();

                    return TenantExternalStateCleanupResult::complete();
                },
            ]);
            $this->app->instance('test.multipass-scout-mutator', $multiPass);
            $this->app->tag('test.multipass-scout-mutator', TenantExternalStateCleaner::TAG);

            $operationUuid = (string) Str::uuid7();
            $blockedExternal = Double::for(TenantExternalStatePurger::class)->strict();
            $blockedExternal->expects('deleteFiles')->never();
            $blockedExternal->expects('deleteExternalState')->never();

            $pass1 = $this->purger($blockedExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
            $this->assertFalse($pass1->initialStageCompleted);
            $this->assertSame(
                [TenantScoutIndexPurger::class => true],
                TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
            );

            $completingExternal = Double::for(TenantExternalStatePurger::class)->strict();
            $completingExternal->expects('deleteFiles');
            $completingExternal->expects('deleteExternalState');

            $pass2 = $this->purger($completingExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
            $this->assertTrue($pass2->completed);
            $this->assertTrue($pass2->initialStageCompleted);
            $this->assertSame(2, $multiPass->cleanCalls);
        } finally {
            PurgerTestScoutModel::$engine = null;
        }
    }

    /**
     * Assert blocked cleaners preserve the first blocked class and skip record writes when nothing completed.
     */
    public function testNoProgressSkipsRecordSaveAndReportsFirstBlockedCleaner(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $operationUuid = (string) Str::uuid7();
        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles')->never();
        $externalState->expects('deleteExternalState')->never();

        $this->purger($externalState)->fenceForDestruction($tenant, $operationUuid, true);

        $first = new FirstRecordingExternalStateCleaner([
            static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::blocked(),
        ]);
        $second = new SecondRecordingExternalStateCleaner([
            static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::blocked(),
        ]);
        $this->app->instance('test.first-blocked', $first);
        $this->app->instance('test.second-blocked', $second);
        $this->app->tag('test.first-blocked', TenantExternalStateCleaner::TAG);
        $this->app->tag('test.second-blocked', TenantExternalStateCleaner::TAG);

        $recordUpdates = 0;
        TenantPurgeRecord::updating(static function () use (&$recordUpdates): void {
            ++$recordUpdates;
        });

        $result = $this->purger($externalState)->purge($tenant->getTenantKey(), $operationUuid, initial: true);

        $this->assertFalse($result->completed);
        $this->assertFalse($result->initialStageCompleted);
        $this->assertSame(FirstRecordingExternalStateCleaner::class, $result->blockedBy);
        $this->assertSame(0, $recordUpdates);
        $this->assertSame([], TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress);
    }

    /**
     * Assert resumable cleaners persist cursors, keep them while blocked, and replace them with completion.
     */
    public function testResumableCleanerPersistsCursorPreservesItWhileBlockedAndCompletes(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $operationUuid = (string) Str::uuid7();

        $cleaner = new RecordingResumableExternalStateCleaner([
            TenantExternalStateCleanupResult::incomplete(['owner' => 'a']),
            TenantExternalStateCleanupResult::blocked(),
            TenantExternalStateCleanupResult::incomplete(['owner' => 'a']),
            TenantExternalStateCleanupResult::complete(),
        ]);

        $this->app->instance('test.resumable-cleaner', $cleaner);
        $this->app->tag('test.resumable-cleaner', TenantExternalStateCleaner::TAG);

        $blockedExternal = Double::for(TenantExternalStatePurger::class)->strict();
        $blockedExternal->expects('deleteFiles')->never();
        $blockedExternal->expects('deleteExternalState')->never();

        $this->purger($blockedExternal)->fenceForDestruction($tenant, $operationUuid, true);

        $recordUpdates = 0;
        TenantPurgeRecord::updating(static function () use (&$recordUpdates): void {
            ++$recordUpdates;
        });

        $pass1 = $this->purger($blockedExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
        $this->assertFalse($pass1->initialStageCompleted);
        $this->assertNull($pass1->blockedBy);
        $this->assertSame(1, $recordUpdates);
        $this->assertSame(
            [RecordingResumableExternalStateCleaner::class => ['owner' => 'a']],
            TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
        );

        $pass2 = $this->purger($blockedExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
        $this->assertFalse($pass2->initialStageCompleted);
        $this->assertSame(RecordingResumableExternalStateCleaner::class, $pass2->blockedBy);
        $this->assertSame(1, $recordUpdates);
        $this->assertSame(
            [RecordingResumableExternalStateCleaner::class => ['owner' => 'a']],
            TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
        );

        $pass3 = $this->purger($blockedExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
        $this->assertFalse($pass3->initialStageCompleted);
        $this->assertNull($pass3->blockedBy);
        $this->assertSame(1, $recordUpdates);

        $completingExternal = Double::for(TenantExternalStatePurger::class)->strict();
        $completingExternal->expects('deleteFiles');
        $completingExternal->expects('deleteExternalState');

        $pass4 = $this->purger($completingExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
        $this->assertTrue($pass4->completed);
        $this->assertTrue($pass4->initialStageCompleted);
        $this->assertSame(
            [RecordingResumableExternalStateCleaner::class => true],
            TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
        );
        $this->assertSame([
            [],
            ['owner' => 'a'],
            ['owner' => 'a'],
            ['owner' => 'a'],
        ], $cleaner->receivedCursors);
    }

    /**
     * Assert duplicate registrations of a resumable cleaner fail preflight.
     */
    public function testRejectsDuplicateResumableExternalStateCleanerRegistrations(): void
    {
        $this->app->instance('test.resumable-1', new RecordingResumableExternalStateCleaner([]));
        $this->app->instance('test.resumable-2', new RecordingResumableExternalStateCleaner([]));
        $this->app->tag('test.resumable-1', TenantExternalStateCleaner::TAG);
        $this->app->tag('test.resumable-2', TenantExternalStateCleaner::TAG);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'Resumable tenant external-state cleaner [' . RecordingResumableExternalStateCleaner::class . '] may only be registered once.',
        );

        $this->app->make(DataOperationPreflight::class)->externalStateCleaners();
    }

    /**
     * Assert multiple tagged instances of one cleaner class checkpoint only when every instance completes.
     */
    public function testRepeatedCleanerClassCheckpointsOnlyAfterAllInstancesComplete(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $operationUuid = (string) Str::uuid7();

        $firstInstance = new FirstRecordingExternalStateCleaner([
            static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::complete(),
            static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::complete(),
        ]);
        $secondInstance = new FirstRecordingExternalStateCleaner([
            static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::incomplete(),
            static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::complete(),
        ]);
        $otherCleaner = new SecondRecordingExternalStateCleaner([
            static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::incomplete(),
            static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::incomplete(),
            static fn (): TenantExternalStateCleanupResult => TenantExternalStateCleanupResult::complete(),
        ]);

        $this->app->instance('test.same-class-1', $firstInstance);
        $this->app->instance('test.same-class-2', $secondInstance);
        $this->app->instance('test.other-cleaner', $otherCleaner);
        $this->app->tag('test.same-class-1', TenantExternalStateCleaner::TAG);
        $this->app->tag('test.same-class-2', TenantExternalStateCleaner::TAG);
        $this->app->tag('test.other-cleaner', TenantExternalStateCleaner::TAG);

        $blockedExternal = Double::for(TenantExternalStatePurger::class)->strict();
        $blockedExternal->expects('deleteFiles')->never();
        $blockedExternal->expects('deleteExternalState')->never();

        $pass1 = $this->purger($blockedExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
        $this->assertFalse($pass1->initialStageCompleted);
        $this->assertSame([], TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress);
        $this->assertSame(1, $firstInstance->cleanCalls);
        $this->assertSame(1, $secondInstance->cleanCalls);

        // Pass 2: both instances of FirstRecordingExternalStateCleaner finish while SecondRecordingExternalStateCleaner stays pending.
        $pass2 = $this->purger($blockedExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
        $this->assertFalse($pass2->initialStageCompleted);
        $this->assertSame(
            [FirstRecordingExternalStateCleaner::class => true],
            TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
        );
        $this->assertSame(2, $firstInstance->cleanCalls);
        $this->assertSame(2, $secondInstance->cleanCalls);

        // Pass 3: both repeated instances are skipped once their class is checkpointed.
        $completingExternal = Double::for(TenantExternalStatePurger::class)->strict();
        $completingExternal->expects('deleteFiles');
        $completingExternal->expects('deleteExternalState');

        $pass3 = $this->purger($completingExternal)->purge($tenant->getTenantKey(), $operationUuid, initial: true);
        $this->assertTrue($pass3->completed);
        $this->assertSame(2, $firstInstance->cleanCalls);
        $this->assertSame(2, $secondInstance->cleanCalls);
        $this->assertSame(3, $otherCleaner->cleanCalls);
    }

    /**
     * Assert purge resumes from row state and commits one terminal fact.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPurgesInBoundedIdempotentDeliveries(): void
    {
        Schema::create('purge_nodes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->unique(['tenant_id', 'id']);
            $table->uuid('parent_id')->nullable();
            $table->foreign(['tenant_id', 'parent_id'])
                ->references(['tenant_id', 'id'])
                ->on('purge_nodes');
        });

        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $parent = (string) Str::uuid7();
        $child = (string) Str::uuid7();
        DB::table('purge_nodes')->insert([
            [
                'id' => $parent,
                'tenant_id' => $tenant->getTenantKey(),
                'parent_id' => null,
            ],
            [
                'id' => $child,
                'tenant_id' => $tenant->getTenantKey(),
                'parent_id' => $parent,
            ],
        ]);

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles')
            ->with(Argument::satisfies(
                fn (Tenant $candidate): bool => $candidate->is(
                    $tenant,
                ),
            ));
        $externalState->expects('deleteExternalState')
            ->with(Argument::satisfies(
                fn (Tenant $candidate): bool => $candidate->is(
                    $tenant,
                ),
            ));

        $purging = 0;
        $purged = 0;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            TenantPurging::class,
            static function () use (&$purging): void {
                ++$purging;
            },
        );
        $events->listen(
            TenantPurged::class,
            static function () use (&$purged): void {
                ++$purged;
            },
        );

        $purger = $this->purger($externalState);
        $operationUuid = (string) Str::uuid7();
        $first = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        $this->assertFalse($first->completed);
        $this->assertNull(
            DB::table('purge_nodes')
                ->where('id', $child)
                ->value('parent_id'),
        );
        $this->assertSame(TenantStatus::Archived, $tenant->fresh()->status);
        $this->assertNull($tenant->fresh()->imported_manifest_hash);

        $second = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
        );
        $third = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
        );
        $repository = $this->app->make(TenantRepository::class);
        $rootCacheKey = $repository->tenantCacheKey(
            $tenant->getTenantKey(),
        );
        $bindingCacheKey = $repository->bindingCacheKey(
            'slug',
            $tenant->slug,
        );
        $repository->findByKey($tenant->getTenantKey());
        $repository->findBySlug($tenant->slug);

        $this->assertNotNull($this->cache()->get($rootCacheKey));
        $this->assertNotNull($this->cache()->get($bindingCacheKey));

        $fourth = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
        );

        $this->assertFalse($second->completed);
        $this->assertFalse($third->completed);
        $this->assertTrue($fourth->completed);
        $stats = TenantPurgeRecord::query()->findOrFail($operationUuid)->table_stats;
        $this->assertSame(2, $stats['purge_nodes']);
        $this->assertSame(1, $stats['tenants']);
        $this->assertNull(Tenant::query()->find($tenant->getTenantKey()));
        $this->assertSame(1, $purging);
        $this->assertSame(1, $purged);
        $this->assertNull($this->cache()->get($rootCacheKey));
        $this->assertNull($this->cache()->get($bindingCacheKey));

        $redelivery = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
        );

        $this->assertTrue($redelivery->completed);
        $this->assertSame($stats, TenantPurgeRecord::query()->findOrFail($operationUuid)->table_stats);
        $this->assertSame(1, $purging);
        $this->assertSame(1, $purged);
    }

    /**
     * Assert purge removes rows tied to the tenant without their own tenant foreign key.
     */
    #[Group('tenancy-security-invariant-table-ownership-classification')]
    public function testPurgesTransitivelyAnchoredAndExemptRows(): void
    {
        Schema::create('purge_projects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid(indexed: false);
            $table->unique(['tenant_id', 'id']);
        });
        Schema::create('purge_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->foreignUuid('project_id');
            $table->sameTenantForeign('purge_projects', 'project_id');
            $table->index(['tenant_id', 'project_id']);
        });
        Schema::create('purge_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->index(['tenant_id', 'id']);
        });
        $this->app->make(TenantTablePolicyRegistrar::class)->register(
            'test',
            new TenantTablePolicy(
                table: 'purge_events',
                tenantForeignKeyExempt: true,
            ),
        );

        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $other = $this->createTenant(TenantStatus::Active);

        foreach ([$tenant, $other] as $owner) {
            $project = (string) Str::uuid7();
            DB::table('purge_projects')->insert([
                'id' => $project,
                'tenant_id' => $owner->getTenantKey(),
            ]);
            DB::table('purge_tasks')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $owner->getTenantKey(),
                'project_id' => $project,
            ]);
            DB::table('purge_events')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $owner->getTenantKey(),
            ]);
        }

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->expects('deleteExternalState');
        $purger = $this->purger($externalState);
        $operationUuid = (string) Str::uuid7();
        $result = $purger->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        for ($delivery = 0; ! $result->completed && $delivery < 20; ++$delivery) {
            $result = $purger->purge(
                $tenant->getTenantKey(),
                $operationUuid,
            );
        }

        $this->assertTrue($result->completed);
        $this->assertNull(Tenant::query()->find($tenant->getTenantKey()));

        foreach (['purge_projects', 'purge_tasks', 'purge_events'] as $table) {
            $this->assertSame(1, TenantPurgeRecord::query()->findOrFail($operationUuid)->table_stats[$table]);
            $this->assertSame(
                [$other->getTenantKey()],
                DB::table($table)->pluck('tenant_id')->all(),
            );
        }
    }

    /**
     * Assert the shared dispatch fence closes activation without lifecycle events.
     */
    public function testFencesProvisioningBeforeWorkerExecution(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenant->withLifecycleMutation(static fn () => $tenant->forceFill([
            'imported_manifest_hash' => str_repeat('a', 32),
            'import_finalization' => ['skipped_rows' => []],
        ])->save());
        $archived = 0;
        $authorized = 0;
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            TenantArchived::class,
            static function () use (&$archived): void {
                ++$archived;
            },
        );
        $events->listen(
            TenantEarlyPurgeAuthorized::class,
            static function () use (&$authorized): void {
                ++$authorized;
            },
        );

        $fenced = $this->purger(
            Double::for(TenantExternalStatePurger::class)->strict(),
        )->fenceForDestruction(
            $tenant,
            (string) Str::uuid7(),
            true,
        );

        $this->assertSame(TenantStatus::Archived, $fenced->status);
        $this->assertTrue(
            $fenced->archived_at?->equalTo(
                $fenced->purge_eligible_at,
            ) ?? false,
        );
        $this->assertNull($fenced->imported_manifest_hash);
        $this->assertNull($fenced->import_finalization);
        $this->assertSame(0, $archived);
        $this->assertSame(0, $authorized);

        $this->expectException(TenantLifecycleException::class);
        $this->expectExceptionMessage(
            'Cannot move a tenant from [archived] to [active]',
        );

        $this->app->make(ActivateTenant::class)->handle($fenced);
    }

    /**
     * Assert ordinary purge uses the complete lifecycle eligibility predicate.
     */
    public function testOrdinaryPurgeFenceUsesLifecycleEligibility(): void
    {
        CarbonImmutable::setTestNow('2026-07-28 12:00:00');

        $tenant = $this->createTenant(TenantStatus::Active);
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = CarbonImmutable::now();
            $tenant->purge_eligible_at = CarbonImmutable::now()->addHour();
            $tenant->save();
        });
        $purger = $this->purger(Double::for(TenantExternalStatePurger::class)->strict());

        try {
            $purger->fenceForDestruction(
                $tenant,
                (string) Str::uuid7(),
                true,
            );

            $this->fail('The open recovery window should refuse ordinary purge.');
        } catch (TenantDataOperationException $exception) {
            $this->assertStringContainsString(
                'Archive the tenant and wait for or close its recovery window',
                $exception->getMessage(),
            );
        }

        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->purge_eligible_at = CarbonImmutable::now();
            $tenant->save();
        });

        $fenced = $purger->fenceForDestruction(
            $tenant,
            (string) Str::uuid7(),
            true,
        );

        $this->assertSame($tenant->getTenantKey(), $fenced->getTenantKey());
    }

    /**
     * Assert discard cannot claim an ordinary archived customer.
     */
    public function testDiscardCannotClaimAnOrdinaryArchivedTenant(): void
    {
        CarbonImmutable::setTestNow('2026-07-28 12:00:00');

        $tenant = $this->createTenant(TenantStatus::Active);
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->status = TenantStatus::Archived;
            $tenant->archived_at = CarbonImmutable::now();
            $tenant->purge_eligible_at = CarbonImmutable::now()->addDay();
            $tenant->save();
        });
        $this->expectException(TenantImportException::class);
        $this->purger(Double::for(TenantExternalStatePurger::class)->strict())->discardImportShell(
            $tenant->getTenantKey(),
            (string) Str::uuid7(),
            str_repeat('a', 32),
            initial: true,
        );
    }

    /**
     * Assert stale-shell cleanup fences only the expected provisioning shell.
     */
    public function testDiscardImportShellFencesExpectedProvisioningShell(): void
    {
        $manifestHash = str_repeat('a', 32);
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenant->withLifecycleMutation(
            function () use ($tenant, $manifestHash): void {
                $tenant->imported_manifest_hash = $manifestHash;
                $tenant->save();
            },
        );
        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles')->never();
        $externalState->expects('deleteExternalState');
        $cleaner = Double::for(TenantExternalStateCleaner::class)->strict();
        $cleaner->expects('validate')->never();
        $cleaner->expects('clean')->never();
        $this->app->instance('test.discard-cleaner', $cleaner);
        $this->app->tag(
            'test.discard-cleaner',
            TenantExternalStateCleaner::TAG,
        );

        $result = $this->purger($externalState)->discardImportShell(
            $tenant->getTenantKey(),
            (string) Str::uuid7(),
            $manifestHash,
            initial: true,
        );

        $this->assertTrue($result->completed);
        $this->assertNull(Tenant::query()->find($tenant->getTenantKey()));
    }

    public function testDiscardResumesOnlyTheOldDatasetsBeforeRemovingTenantRows(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->forTenant($tenant, static fn () => TenantDomain::create([
            'domain' => 'discard.example.com', 'type' => 'app', 'is_primary' => false,
        ]));
        $hash = str_repeat('a', 32);
        $tenant->withLifecycleMutation(static fn () => $tenant->forceFill([
            'imported_manifest_hash' => $hash,
            'import_finalization' => ['participants' => ['12', 'audit']],
        ])->save());
        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $external->expects('deleteExternalState');
        $purger = $this->purger($external);
        $discard = static fn () => $purger->discardImportShell($tenant->id, (string) Str::uuid7(), $hash);
        $this->assertThrows($discard, TenantImportException::class, 'missing cleanup owner for dataset [12]');
        $this->assertNull($tenant->refresh()->purge_started_at);

        $cleaner = Double::for(CleansDiscardedImports::class)->strict();
        $this->app->instance('staging', $cleaner);
        $this->app->tag('staging', TenantExternalStateCleaner::TAG);
        $owners = [];
        foreach (['audit', 'added', '12'] as $key) {
            $owner = Double::for(TenantArchiveParticipant::class)->strict();
            $owner->allows('key')->returns($key);
            $owner->allows('version')->returns(1);
            $this->app->instance("dataset.{$key}", $owner);
            $this->app->tag("dataset.{$key}", TenantArchiveParticipant::TAG);
            $owners[$key] = $owner;
        }
        $attempts = 0;
        $owners['12']->expects('discard')->times(2)->resolves(function (Tenant $shell, string $manifestHash) use ($hash, &$attempts): TenantArchiveResult {
            $this->assertSame($hash, $manifestHash);
            $this->assertTrue($shell->isDiscardingImportShell());
            $this->assertSame(1, TenantDomain::query()->count());

            return ++$attempts === 1 ? TenantArchiveResult::blocked() : TenantArchiveResult::complete();
        });
        $owners['audit']->expects('discard')->times(1)->returns(TenantArchiveResult::complete());
        $blocked = $discard();
        $this->assertFalse($blocked->initialStageCompleted);
        $this->assertSame('participant:12', $blocked->blockedBy);
        $this->assertSame(['audit' => true], $tenant->refresh()->import_finalization['discarded_participants']);
        $rows = $discard();
        $this->assertTrue($rows->initialStageCompleted);
        $this->assertFalse($rows->completed);
        $this->assertTrue($purger->discardImportShell($tenant->id, (string) Str::uuid7(), $hash, initial: false)->completed);
        $this->assertNull($tenant->fresh());
    }

    #[WithConfig('database.connections.sessions', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'pool' => ['testing_enabled' => true, 'max_connections' => 1],
    ])]
    public function testDiscardResumesSetupCleanersAcrossReplacementCommandsBeforeDeletingRows(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $key = $tenant->getTenantKey();
        $hash = str_repeat('a', 32);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->forTenant($tenant, static fn () => TenantDomain::create([
            'domain' => 'setup.example.com', 'type' => 'app', 'is_primary' => false,
        ]));
        $tenant->withLifecycleMutation(static fn () => $tenant->forceFill([
            'imported_manifest_hash' => $hash,
            'import_finalization' => ['skipped_rows' => ['entries' => 3]],
        ])->save());

        $paged = new RecordingResumableExternalStateCleaner([
            TenantExternalStateCleanupResult::incomplete(['owner' => 'a']),
            TenantExternalStateCleanupResult::blocked(),
            TenantExternalStateCleanupResult::complete(),
        ]);
        $sibling = new FirstRecordingExternalStateCleaner([
            function () use ($tenancy, $key): TenantExternalStateCleanupResult {
                $this->assertSame(0, $this->app->make(PoolManager::class)->pool('sessions')->getBorrowedCount());
                $this->assertSame($key, $tenancy->tenantKey());
                $this->assertSame(1, TenantDomain::query()->count());
                $tenancy->ensureTenantWriteAllowed('setup cleanup');

                return TenantExternalStateCleanupResult::complete();
            },
        ]);
        $this->app->instance('test.paged', $paged);
        $this->app->instance('test.sibling', $sibling);
        $purgeOnly = Double::for(TenantExternalStateCleaner::class)->strict();
        $this->app->instance('test.purge-only', $purgeOnly);
        $this->app->tag(['test.paged', 'test.sibling', 'test.purge-only'], TenantExternalStateCleaner::TAG);
        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $external->expects('deleteFiles')->never();
        $external->expects('deleteExternalState');
        $purger = $this->purger($external);
        $first = (string) Str::uuid7();
        $second = (string) Str::uuid7();
        DB::connection('sessions')->selectOne('select 1');
        $this->assertFalse($purger->discardImportShell($key, $first, $hash)->initialStageCompleted);
        $blocked = $purger->discardImportShell($key, $first, $hash);
        $this->assertSame($paged::class, $blocked->blockedBy);
        $this->assertSame(['entries' => 3], $tenant->fresh()->import_finalization['skipped_rows']);
        $this->assertTrue(DB::table('tenant_domains')->where('tenant_id', $key)->exists());

        $rows = $purger->discardImportShell($key, $second, $hash);
        $this->assertTrue($rows->initialStageCompleted);
        $this->assertFalse($rows->completed);
        $this->assertTrue($purger->discardImportShell($key, $second, $hash, initial: false)->completed);
        $this->assertSame([[], ['owner' => 'a'], ['owner' => 'a']], $paged->receivedCursors);
        $purgeOnly->unused();
        $this->assertSame(1, $sibling->cleanCalls);
        $this->assertNull($tenant->fresh());
        $this->assertFalse(TenantPurgeRecord::query()->whereKey([$first, $second])->exists());
    }

    public function testDiscardFinishesCleanupBeforeDeletingClaimedRootsEvenBeforeSetup(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $key = $tenant->getTenantKey();
        $hash = str_repeat('b', 32);
        $tenant->withLifecycleMutation(static fn () => $tenant->forceFill([
            'imported_manifest_hash' => $hash,
            'import_finalization' => ['roots' => ['uploads']],
        ])->save());
        $cleaner = new RecordingResumableExternalStateCleaner([
            TenantExternalStateCleanupResult::incomplete(['owner' => 'a']),
            TenantExternalStateCleanupResult::complete(),
        ]);
        $this->app->instance('test.staged', $cleaner);
        $this->app->tag('test.staged', TenantExternalStateCleaner::TAG);
        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $attempts = 0;
        $external->expects('deleteFiles')->times(2)->resolves(function (Tenant $shell) use ($cleaner, &$attempts): void {
            $this->assertSame([[], ['owner' => 'a']], $cleaner->receivedCursors);
            $this->assertSame(['uploads'], $shell->import_finalization['roots']);
            $this->assertArrayNotHasKey('skipped_rows', $shell->import_finalization);
            if (++$attempts === 1) {
                throw new RuntimeException('Root removal interrupted');
            }
        });
        $external->expects('deleteExternalState');
        $purger = $this->purger($external);
        $operation = (string) Str::uuid7();
        $this->assertFalse($purger->discardImportShell($key, $operation, $hash)->initialStageCompleted);
        $this->assertThrows(fn () => $purger->discardImportShell($key, $operation, $hash), RuntimeException::class, 'Root removal interrupted');
        $this->assertTrue($purger->discardImportShell($key, $operation, $hash)->completed);
    }

    /**
     * Assert stale serving configuration cannot strand an import shell.
     */
    public function testDiscardImportShellDeletesDomainsWithRemovedConfiguration(): void
    {
        $manifestHash = str_repeat('a', 32);
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenant->withLifecycleMutation(
            function () use ($tenant, $manifestHash): void {
                $tenant->imported_manifest_hash = $manifestHash;
                $tenant->save();
            },
        );
        $domainKey = (string) Str::uuid7();
        DB::table('tenant_domains')->insert([
            'id' => $domainKey,
            'tenant_id' => $tenant->getTenantKey(),
            'domain' => "{$domainKey}.old.example.com",
            'platform_domain_key' => 'removed-key',
            'subdomain' => 'acme',
            'base_domain' => 'old.example.com',
            'registrable_domain' => 'example.com',
            'type' => 'removed-role',
            'primary_slot' => "domain:{$domainKey}",
            'canonical_behavior' => 'serve',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $tenancy = $this->app->make(TenancyManager::class);
        $outer = $this->createTenant(TenantStatus::Active);
        $tenancy->setTenant($outer);
        $observed = 0;
        TenantDomain::deleting(function () use ($tenancy, $tenant, &$observed): void {
            ++$observed;
            $this->assertSame($tenant->getTenantKey(), $tenancy->tenantKey());
            $this->assertTrue($tenancy->isBypassed());
            $this->assertSame(TenantStatus::Archived, $tenancy->tenant()->getTenantStatus());
        });

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles')->never();
        $externalState->expects('deleteExternalState');
        $purger = $this->purger($externalState);
        $operationUuid = (string) Str::uuid7();
        $result = $purger->discardImportShell(
            $tenant->getTenantKey(),
            $operationUuid,
            $manifestHash,
            initial: true,
        );

        $this->assertFalse($result->completed);
        $repository = $this->app->make(TenantRepository::class);
        $rootCacheKey = $repository->tenantCacheKey($tenant->getTenantKey());
        $bindingCacheKey = $repository->bindingCacheKey('slug', $tenant->slug);
        $repository->findByKey($tenant->getTenantKey());
        $repository->findBySlug($tenant->slug);
        $this->assertNotNull($this->cache()->get($rootCacheKey));
        $this->assertNotNull($this->cache()->get($bindingCacheKey));

        for ($delivery = 0; ! $result->completed && $delivery < 10; ++$delivery) {
            $result = $purger->discardImportShell(
                $tenant->getTenantKey(),
                $operationUuid,
                $manifestHash,
                initial: false,
            );
        }

        $this->assertTrue($result->completed);
        $this->assertNull(
            DB::table('tenant_domains')->find($domainKey),
        );
        $this->assertNull(Tenant::query()->find($tenant->getTenantKey()));
        $this->assertNull(TenantPurgeRecord::query()->find($operationUuid));
        $this->assertNull($this->cache()->get($rootCacheKey));
        $this->assertNull($this->cache()->get($bindingCacheKey));
        $this->assertSame(1, $observed);
        $this->assertSame($outer->getTenantKey(), $tenancy->tenantKey());
        $this->assertFalse($tenancy->isBypassed());
    }

    /**
     * Assert stale-shell cleanup rejects changed provisioning provenance.
     */
    public function testDiscardImportShellRejectsChangedProvisioningShell(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenant->withLifecycleMutation(function () use ($tenant): void {
            $tenant->imported_manifest_hash = str_repeat('a', 32);
            $tenant->save();
        });

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'no longer matches the lifecycle state or manifest provenance',
        );

        $this->purger(Double::for(TenantExternalStatePurger::class)->strict())
            ->discardImportShell(
                $tenant->getTenantKey(),
                (string) Str::uuid7(),
                str_repeat('b', 32),
            );
    }

    /**
     * Assert stale-shell cleanup rejects an unfenced archived shell.
     */
    public function testDiscardImportShellRejectsArchivedShellWithProvenance(): void
    {
        $manifestHash = str_repeat('a', 32);
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $tenant->withLifecycleMutation(
            function () use ($tenant, $manifestHash): void {
                $tenant->status = TenantStatus::Archived;
                $tenant->archived_at = CarbonImmutable::now();
                $tenant->purge_eligible_at = CarbonImmutable::now();
                $tenant->imported_manifest_hash = $manifestHash;
                $tenant->save();
            },
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'no longer matches the lifecycle state or manifest provenance',
        );

        $this->purger(Double::for(TenantExternalStatePurger::class)->strict())
            ->discardImportShell(
                $tenant->getTenantKey(),
                (string) Str::uuid7(),
                $manifestHash,
            );
    }

    /**
     * Assert a missing stale shell is already completely discarded.
     */
    public function testDiscardImportShellAcceptsAnAbsentTarget(): void
    {
        $result = $this->purger(
            Double::for(TenantExternalStatePurger::class)->strict(),
        )->discardImportShell(
            (string) Str::uuid7(),
            (string) Str::uuid7(),
            str_repeat('a', 32),
        );

        $this->assertTrue($result->completed);
    }

    /**
     * Assert an active tenant cannot enter destructive purge.
     */
    public function testRejectsAnIneligibleTenant(): void
    {
        $tenant = $this->createTenant(TenantStatus::Active);

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage(
            'Archive the tenant and wait for or close its recovery window',
        );

        $this->purger(Double::for(TenantExternalStatePurger::class)->strict())
            ->purge(
                $tenant->getTenantKey(),
                (string) Str::uuid7(),
                initial: true,
            );
    }

    public function testRetryKeepsCommittedCountsAndPermanentlyDeletesSoftDeletedModels(): void
    {
        config()->set('tenancy.data_operations.chunks_per_delivery', 100);
        Schema::create('purge_soft_items', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->softDeletes();
        });
        $this->app->make(TenantTablePolicyRegistrar::class)->register('test', new TenantTablePolicy(
            table: 'purge_soft_items',
            purge: PurgeStrategy::ViaModel,
            purgeModel: SoftPurgeItem::class,
        ));
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $key = $tenant->getTenantKey();
        DB::table('purge_soft_items')->insert([
            ['id' => (string) Str::uuid7(), 'tenant_id' => $key, 'deleted_at' => null],
            ['id' => (string) Str::uuid7(), 'tenant_id' => $key, 'deleted_at' => CarbonImmutable::now()],
        ]);
        $deleted = [];
        SoftPurgeItem::forceDeleted(static function (SoftPurgeItem $model) use (&$deleted): void {
            $deleted[] = $model->getKey();
        });
        $failure = new RuntimeException('External cleanup interrupted.');
        $attempt = 0;
        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $external->expects('deleteExternalState')->times(2)->resolves(static function () use (&$attempt, $failure): void {
            if (++$attempt === 1) {
                throw $failure;
            }
        });
        $operation = (string) Str::uuid7();
        $purger = $this->purger($external);
        try {
            $purger->purge($key, $operation);
            $this->fail('Expected external cleanup to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception, $exception->getMessage());
        }
        $record = TenantPurgeRecord::query()->findOrFail($operation);
        $this->assertNull($record->completed_at);
        $this->assertSame(2, $record->table_stats['purge_soft_items']);
        $this->assertCount(2, $deleted);
        $this->assertSame(0, DB::table('purge_soft_items')->count());
        $this->assertNull($purger->completedResult($key, $operation));

        $this->assertTrue($purger->purge($key, $operation)->completed);
        $record->refresh();
        $this->assertNotNull($record->completed_at);
        $this->assertSame(2, $record->table_stats['purge_soft_items']);
    }

    public function testQueuedPurgeRefusesNewTablesAfterReview(): void
    {
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $plan = $this->app->make(PurgeTenant::class)->plan($tenant);
        Schema::create('later_items', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
        });
        $id = (string) Str::uuid7();
        DB::table('later_items')->insert(['id' => $id, 'tenant_id' => $tenant->getTenantKey()]);

        try {
            $this->purger(Double::for(TenantExternalStatePurger::class)->strict())->purge(
                $tenant->getTenantKey(),
                (string) Str::uuid7(),
                true,
                $plan->fingerprint(),
            );
            $this->fail('The worker accepted a different purge plan.');
        } catch (TenantDataOperationException $exception) {
            $this->assertStringContainsString('changed after review', $exception->getMessage());
        }

        $this->assertTrue(DB::table('later_items')->where('id', $id)->exists());
    }

    public function testPurgesTenantOwnedTableWithIncrementingPrimaryKey(): void
    {
        config()->set('tenancy.data_operations.chunks_per_delivery', 50);
        Schema::create('purge_incrementing_orders', static function (Blueprint $table): void {
            $table->id();
            $table->tenantUuid();
            $table->string('number');
        });

        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $other = $this->createTenant(TenantStatus::Active);

        DB::table('purge_incrementing_orders')->insert([
            ['tenant_id' => $tenant->getTenantKey(), 'number' => 'A-1'],
            ['tenant_id' => $tenant->getTenantKey(), 'number' => 'A-2'],
            ['tenant_id' => $other->getTenantKey(), 'number' => 'B-1'],
        ]);

        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $external->expects('deleteFiles');
        $external->expects('deleteExternalState');

        $operation = (string) Str::uuid7();
        $result = $this->purger($external)->purge($tenant->getTenantKey(), $operation, initial: true);

        $this->assertTrue($result->completed);
        $this->assertSame(
            ['B-1'],
            DB::table('purge_incrementing_orders')->pluck('number')->all(),
        );
        $this->assertSame(2, TenantPurgeRecord::query()->findOrFail($operation)->table_stats['purge_incrementing_orders'] ?? null);
    }

    public function testProgressVetoRollsBackTheDeletionChunk(): void
    {
        Schema::create('purge_items', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
        });
        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $operation = (string) Str::uuid7();
        $id = (string) Str::uuid7();
        DB::table('purge_items')->insert(['id' => $id, 'tenant_id' => $tenant->getTenantKey()]);
        $failure = new TenancyException('Rejected.');
        TenantPurgeRecord::updating(static fn () => throw $failure);

        try {
            $this->purger(Double::for(TenantExternalStatePurger::class)->strict())->purge($tenant->getTenantKey(), $operation);
            $this->fail('Expected the progress veto to stop the purge.');
        } catch (TenancyException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertTrue(DB::table('purge_items')->where('id', $id)->exists());
        $record = TenantPurgeRecord::query()->findOrFail($operation);
        $this->assertSame([], $record->table_stats);
        $this->assertNull($record->completed_at);
    }

    public function testCompletedPurgeRetriesCacheInvalidationWithoutRepeatingTheEvent(): void
    {
        $tenant = $this->createTenant(TenantStatus::Active);
        $key = $tenant->getTenantKey();
        $repository = $this->app->make(TenantRepository::class);
        $snapshot = $repository->tenantCacheKey($key);
        DB::table('tenants')->where('id', $key)->update([
            'status' => TenantStatus::Archived->value, 'archived_at' => now(), 'purge_eligible_at' => now(),
        ]);

        $operation = (string) Str::uuid7();
        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $this->purger($external)->fenceForDestruction($tenant, $operation, true);
        $repository->findBySlug($tenant->slug);

        $failure = new RuntimeException('Cache unavailable after commit.');
        $unavailable = Double::for($repository)->passthru();
        $unavailable->expects('forgetMany')->with($repository->cacheKeysFor($tenant))->throws($failure);
        $this->app->instance(TenantRepository::class, $unavailable->instance());
        $external->expects('deleteExternalState');
        $events = [];
        $this->app->make(Dispatcher::class)->listen(TenantPurged::class, static function (TenantPurged $event) use (&$events): void {
            $events[] = $event->tableStats;
        });

        try {
            $this->purger($external)->purge($key, $operation);
            $this->fail('Expected the cache failure after completion.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }
        $this->assertNotNull($this->cache()->get($snapshot));
        $this->app->instance(TenantRepository::class, $repository);
        $this->assertTrue($this->purger($external)->purge($key, $operation)->completed);
        $this->assertNull($repository->findBySlug($tenant->slug));
        $this->assertSame([['tenants' => 1]], $events);
    }

    public function testRetriesTaggedCacheInvalidationBeforeFinalizingPurgeAndDiscard(): void
    {
        $tenant = $this->createTenant(TenantStatus::Active);
        $key = $tenant->getTenantKey();
        DB::table('tenants')->where('id', $key)->update([
            'status' => TenantStatus::Archived->value,
            'archived_at' => now(),
            'purge_eligible_at' => now(),
        ]);

        $attempts = 0;
        $invalidated = [];
        $failure = new RuntimeException('Cache invalidation failed before purge finalization.');
        $invalidator = new class($attempts, $invalidated, $failure) implements TenantCacheInvalidator {
            /**
             * @param list<array{tenant: string, rootPresent: bool, txLevel: int}> $invalidated
             */
            public function __construct(
                public int &$attempts,
                public array &$invalidated,
                private readonly RuntimeException $failure,
            ) {
            }

            public function invalidateTenantCache(string $tenantKey): void
            {
                ++$this->attempts;
                $this->invalidated[] = [
                    'tenant' => $tenantKey,
                    'rootPresent' => DB::table('tenants')->where('id', $tenantKey)->exists(),
                    'txLevel' => DB::transactionLevel(),
                ];

                if ($this->attempts === 1) {
                    throw $this->failure;
                }
            }
        };

        $this->app->instance('test.purge_cache_invalidator', $invalidator);
        $this->app->tag(['test.purge_cache_invalidator'], TenantCacheInvalidator::TAG);

        $operation = (string) Str::uuid7();
        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $external->allows('deleteExternalState');
        $purger = $this->purger($external);
        $purger->fenceForDestruction($tenant, $operation, true);

        try {
            $purger->purge($key, $operation);
            $this->fail('Expected the tagged cache invalidator failure to propagate before finalization.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, $attempts);
        $this->assertTrue($invalidated[0]['rootPresent']);
        $this->assertSame(DB::transactionLevel(), $invalidated[0]['txLevel']);
        $this->assertTrue(DB::table('tenants')->where('id', $key)->exists());
        $this->assertNull($purger->completedResult($key, $operation));

        $this->assertTrue($purger->purge($key, $operation)->completed);
        $this->assertSame(2, $attempts);
        $this->assertFalse(DB::table('tenants')->where('id', $key)->exists());

        // Stale-shell discard also invokes tagged cache invalidators before deleting the shell.
        $shell = $this->createTenant(TenantStatus::Provisioning);
        $shellHash = str_repeat('b', 32);
        DB::table('tenants')->where('id', $shell->getTenantKey())->update([
            'imported_manifest_hash' => $shellHash,
        ]);
        $discardOperation = (string) Str::uuid7();
        $purger->fenceForDestruction($shell, $discardOperation, false, $shellHash);
        $this->assertTrue($purger->discardImportShell($shell->getTenantKey(), $discardOperation, $shellHash)->completed);
        $this->assertSame(3, $attempts);
        $this->assertSame($shell->getTenantKey(), $invalidated[2]['tenant']);
        $this->assertFalse(DB::table('tenants')->where('id', $shell->getTenantKey())->exists());
    }

    /**
     * Assert database-only apps can boot and purge cleanly without touching Redis when Redis purge and tenant cache are disabled.
     */
    #[DefineEnvironment('withDatabaseOnlyNoRedis')]
    public function testPurgesWithoutTouchingRedisWhenTenantCacheAndRedisPurgeAreDisabled(): void
    {
        $connection = config()->string('tenancy.data_operations.connection');
        $this->assertSame('database', config()->string("queue.connections.{$connection}.driver"));

        $redis = Double::for(RedisFactory::class)->strict();
        $redis->expects('connection')->never();
        $this->app->instance(RedisFactory::class, $redis->instance());

        $tenant = $this->createTenant(TenantStatus::Provisioning);
        $operationUuid = (string) Str::uuid7();

        $result = $this->app->make(TenantPurger::class)->purge(
            $tenant->getTenantKey(),
            $operationUuid,
            initial: true,
        );

        $this->assertTrue($result->completed);
        $this->assertNull(Tenant::query()->find($tenant->getTenantKey()));
    }

    /**
     * Configure a valid database-only no-Redis tenancy environment before boot.
     */
    protected function withDatabaseOnlyNoRedis(Application $app): void
    {
        $app->make(Repository::class)->set([
            'cache.stores.tenant' => null,
            'tenancy.redis.purge_connections' => [],
            'tenancy.data_operations.lock_store' => 'database',
            'queue.connections.database-tenancy' => [
                'driver' => 'database',
                'table' => 'jobs',
                'queue' => 'tenancy-data',
                'retry_after' => 3900,
            ],
            'tenancy.data_operations.connection' => 'database-tenancy',
        ]);
    }

    /**
     * Return the tenant purger.
     */
    private function purger(
        TenantExternalStatePurger $externalState,
    ): TenantPurger {
        return new TenantPurger(
            $this->app->make(Repository::class),
            $this->app->make(DataOperationPreflight::class),
            $externalState,
            $this->app->make(TenantRepository::class),
            $this->app->make(TenantAccessCache::class),
            $this->app->make(TenancyManager::class),
            $this->app->make(Dispatcher::class),
            $this->app->make(ExceptionHandler::class),
        );
    }

    /**
     * Return the tenancy cache store.
     */
    private function cache(): CacheRepository
    {
        return $this->app
            ->make(CacheFactory::class)
            ->store('array');
    }

    /**
     * Create a tenant fixture.
     */
    private function createTenant(TenantStatus $status): Tenant
    {
        /** @var Tenant $tenant */
        $tenant = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Acme',
            'slug' => strtolower((string) Str::uuid7()),
        ], $status);

        return $tenant;
    }
}

class SoftPurgeItem extends Model
{
    use HasUuids;
    use SoftDeletes;

    protected ?string $table = 'purge_soft_items';
}

abstract class RecordingExternalStateCleaner implements TenantExternalStateCleaner
{
    public int $cleanCalls = 0;

    /**
     * @param list<Closure(Model&TenantContract): TenantExternalStateCleanupResult> $responses
     * @param null|Closure(): void $onValidate
     */
    public function __construct(
        private array $responses,
        private ?Closure $onValidate = null,
    ) {
    }

    public function validate(): void
    {
        if ($this->onValidate !== null) {
            ($this->onValidate)();
        }
    }

    public function clean(TenantContract&Model $tenant): TenantExternalStateCleanupResult
    {
        $index = $this->cleanCalls++;

        return ($this->responses[$index])($tenant);
    }
}

class FirstRecordingExternalStateCleaner extends RecordingExternalStateCleaner implements CleansDiscardedImports
{
}

class SecondRecordingExternalStateCleaner extends RecordingExternalStateCleaner
{
}

class RecordingResumableExternalStateCleaner implements ResumableTenantExternalStateCleaner, CleansDiscardedImports
{
    /** @var list<array<string, mixed>> */
    public array $receivedCursors = [];

    /**
     * @param list<TenantExternalStateCleanupResult> $responses
     */
    public function __construct(
        private array $responses,
    ) {
    }

    public function validate(): void
    {
    }

    public function clean(TenantContract&Model $tenant, array $cursor = []): TenantExternalStateCleanupResult
    {
        $index = count($this->receivedCursors);
        $this->receivedCursors[] = $cursor;

        return $this->responses[$index];
    }
}

class PurgerTestScoutModel extends Model
{
    use HasUuids;
    use Searchable;
    use TenantScoped;

    protected ?string $table = 'purger_test_scout_models';

    public static ?Engine $engine = null;

    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }

    public function indexableAs(): string
    {
        return 'purger_test_scout_models';
    }
}
