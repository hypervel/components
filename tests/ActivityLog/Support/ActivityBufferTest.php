<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Support;

use Hypervel\ActivityLog\Exceptions\CouldNotLogActivity;
use Hypervel\ActivityLog\Exceptions\InvalidConfiguration;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\ActivityLog\Support\ActivityLogConfiguration;
use Hypervel\Database\Connection;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Casts\AsBinary;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\DatabaseTransactionsManager;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\Models\User;
use Hypervel\Tests\ActivityLog\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;

class ActivityBufferTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Enable activity buffering for each test.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();

        config()->set('activity-log.buffer.enabled', true);
    }

    public function testBuffersActivitiesInsteadOfSavingThemImmediately(): void
    {
        activity()->log('buffered activity');

        $this->assertSame(0, Activity::query()->count());
        $this->assertTrue($this->buffer()->hasPending());
    }

    public function testFlushesBufferedActivitiesToTheDatabase(): void
    {
        $firstActivity = activity()->log('first activity');
        activity()->log('second activity');

        $this->assertNotNull($firstActivity);
        $this->assertSame(0, Activity::query()->count());

        $this->buffer()->flush();

        $this->assertNull($firstActivity->getKey());
        $this->assertSame(2, Activity::query()->count());
        $this->assertSame('first activity', Activity::query()->firstOrFail()->description);
        $this->assertSame(
            'second activity',
            Activity::query()->orderByDesc('id')->firstOrFail()->description,
        );
    }

    public function testGeneratesUniqueIdsOnTheReturnedActivityBeforeFlushing(): void
    {
        Schema::create('uuid_activity_log', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer');
            $table->jsonb('attribute_changes')->nullable();
            $table->jsonb('properties')->nullable();
            $table->timestamps();
        });

        try {
            config()->set('activity-log.activity_model', UuidActivityLog::class);

            $activity = activity()->log('uuid activity');

            $this->assertNotNull($activity);
            // Prevent the final equality from passing vacuously on null === null.
            $this->assertNotNull($activity->getKey());
            $this->assertSame(0, UuidActivityLog::query()->count());

            $this->buffer()->flush();

            $this->assertSame(
                $activity->getKey(),
                UuidActivityLog::query()->firstOrFail()->getKey(),
            );
        } finally {
            ActivityBuffer::finalizeCurrent();
            Schema::dropIfExists('uuid_activity_log');
        }
    }

    public function testSavesActivitiesImmediatelyWhenBufferIsDisabled(): void
    {
        config()->set('activity-log.buffer.enabled', false);

        activity()->log('immediate activity');

        $this->assertSame(1, Activity::query()->count());
        $this->assertNull(ActivityBuffer::current());
    }

    public function testFlushesWithCorrectProperties(): void
    {
        $properties = ['key' => 'value', 'nested' => ['sub' => 'data']];

        activity()
            ->withProperties($properties)
            ->log('activity with properties');

        $this->buffer()->flush();

        $activity = Activity::query()->firstOrFail();

        $this->assertSame('activity with properties', $activity->description);
        $this->assertSame('value', $activity->getProperty('key'));
        $this->assertSame('data', $activity->getProperty('nested.sub'));
    }

    public function testFlushesWithCorrectSubjectAndCauser(): void
    {
        $article = Article::query()->firstOrFail();
        $user = User::query()->firstOrFail();

        activity()
            ->performedOn($article)
            ->causedBy($user)
            ->log('activity with relations');

        $this->buffer()->flush();

        $activity = Activity::query()->firstOrFail();

        $this->assertSame($article->getMorphClass(), $activity->subject_type);
        $this->assertSame($article->getKey(), $activity->subject_id);
        $this->assertSame($user->getMorphClass(), $activity->causer_type);
        $this->assertSame($user->getKey(), $activity->causer_id);
    }

    public function testFlushesWithCorrectLogName(): void
    {
        activity('custom-log')->log('named log activity');

        $this->buffer()->flush();

        $this->assertSame('custom-log', Activity::query()->firstOrFail()->log_name);
    }

    public function testFlushesWithCorrectEvent(): void
    {
        activity()
            ->event('created')
            ->log('event activity');

        $this->buffer()->flush();

        $this->assertSame('created', Activity::query()->firstOrFail()->event);
    }

    public function testFlushesWithCorrectAttributeChanges(): void
    {
        activity()
            ->withChanges(['attributes' => ['name' => 'new'], 'old' => ['name' => 'old']])
            ->log('changes activity');

        $this->buffer()->flush();

        $activity = Activity::query()->firstOrFail();

        $this->assertSame([
            'attributes' => ['name' => 'new'],
            'old' => ['name' => 'old'],
        ], $activity->attribute_changes->toArray());
    }

    public function testPreservesACustomCreatedAtTimestamp(): void
    {
        $customDate = now()->subDays(5);

        activity()
            ->createdAt($customDate)
            ->log('backdated activity');

        $this->buffer()->flush();

        $this->assertSame(
            $customDate->toAtomString(),
            Activity::query()->firstOrFail()->created_at?->toAtomString(),
        );
    }

    public function testBufferedInsertHookReceivesTimestampsAndControlsTheStoredColumns(): void
    {
        $model = new class extends Activity {
            protected function getAttributesForInsert(): array
            {
                $attributes = parent::getAttributesForInsert();
                $attributes['description'] = $attributes['created_at'];
                unset($attributes['updated_at']);

                return $attributes;
            }
        };
        config()->set('activity-log.activity_model', $model::class);

        $activity = activity()->log('custom insert');
        $this->buffer()->flush();

        $this->assertNull($activity->created_at);
        $row = Activity::query()->toBase()->sole();
        $this->assertNotNull($row->created_at);
        $this->assertSame($row->created_at, $row->description);
        $this->assertNull($row->updated_at);
    }

    public function testSetsTimestampsAutomaticallyWhenNotProvided(): void
    {
        activity()->log('auto timestamp');

        $this->buffer()->flush();

        $activity = Activity::query()->firstOrFail();

        $this->assertNotNull($activity->created_at);
        $this->assertNotNull($activity->updated_at);
    }

    public function testIsANoOpWhenFlushingAnEmptyBuffer(): void
    {
        $this->buffer()->flush();

        $this->assertSame(0, Activity::query()->count());
    }

    public function testClearsTheBufferAfterFlushing(): void
    {
        activity()->log('will be flushed');

        $buffer = $this->buffer();

        $this->assertTrue($buffer->hasPending());
        $this->assertSame(1, $buffer->count());

        $buffer->flush();

        $this->assertFalse($buffer->hasPending());
        $this->assertSame(0, $buffer->count());
    }

    public function testCanFlushMultipleTimesSafely(): void
    {
        activity()->log('first');

        $buffer = $this->buffer();

        $buffer->flush();
        $buffer->flush();

        $this->assertSame(1, Activity::query()->count());
    }

    public function testResolvesDescriptionPlaceholdersBeforeBuffering(): void
    {
        $article = Article::create(['name' => 'my article']);

        activity()
            ->performedOn($article)
            ->log('Subject is :subject.name');

        $this->buffer()->flush();

        $this->assertSame(
            'Subject is my article',
            Activity::query()->firstOrFail()->description,
        );
    }

    public function testWrapperRollbackRemovesDirectAndCommittedInnerActivities(): void
    {
        $database = $this->app->make('db');
        $connection = $database->connection();
        config()->set('activity-log.buffer.batch_size', 3);
        (new DatabaseTransactionsManager(['sqlite']))->beginTransactions($database);

        try {
            activity()->log('wrapper');
            $connection->transaction(static fn () => activity()->log('inner commit'));
            $connection->beginTransaction();
            activity()->log('inner rollback');
            $connection->rollBack();

            $this->assertSame(['wrapper', 'inner commit'], Activity::query()->orderBy('id')->pluck('description')->all());

            $connection->beginTransaction();
            // The missing description fails the first batch, leaving the fourth row unattempted.
            $this->buffer()->add(new Activity);
            $connection->transaction(static function (): void {
                activity()->log('second in batch');
                activity()->log('third in batch');
                activity()->log('unattempted');
            });

            try {
                $connection->commit();
                $this->fail('Expected the first insert to fail.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('activity_log.description', $exception->getMessage());
            }

            $this->assertSame(1, $this->buffer()->count());
        } finally {
            $connection->rollBack(0);
        }

        $this->assertSame(0, $this->buffer()->count());
        ActivityBuffer::finalizeCurrent();
        $this->assertSame(0, Activity::query()->count());
    }

    public function testTransactionRowsRemainStagedUntilTheOuterCommit(): void
    {
        $connection = $this->activityConnection();
        $connection->beginTransaction();

        try {
            activity()->log('staged activity');

            $this->assertSame(0, Activity::query()->count());
            $this->assertSame(1, $this->buffer()->count());
            $this->assertFalse($this->buffer()->canFlush());
        } finally {
            $connection->commit();
        }

        $this->assertSame(1, $this->buffer()->count());
        $this->assertTrue($this->buffer()->canFlush());

        $this->buffer()->flush();

        $this->assertSame(['staged activity'], Activity::query()->pluck('description')->all());
    }

    public function testNestedRollbackDiscardsOnlyTheSavepointRows(): void
    {
        $connection = $this->activityConnection();
        $connection->beginTransaction();

        try {
            activity()->log('outer activity');
            $connection->beginTransaction();
            activity()->log('savepoint activity');
            $connection->rollBack();

            $this->assertSame(1, $connection->transactionLevel());
            $this->assertSame(1, $this->buffer()->count());
        } finally {
            $connection->commit();
        }

        $this->buffer()->flush();

        $this->assertSame(['outer activity'], Activity::query()->pluck('description')->all());
    }

    public function testForeignCommitCannotPromoteAnActivityTransactionRow(): void
    {
        $activityConnection = $this->activityConnection();
        $foreignConnection = $this->foreignConnection();
        $activityConnection->beginTransaction();

        try {
            activity()->log('rolled back activity');
            $foreignConnection->beginTransaction();
            $foreignConnection->commit();

            $this->assertSame(1, $this->buffer()->count());
        } finally {
            $activityConnection->rollBack();
        }

        $this->buffer()->flush();

        $this->assertSame(0, Activity::query()->count());
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testForeignRollbackCannotDiscardAnActivityTransactionRow(): void
    {
        $activityConnection = $this->activityConnection();
        $foreignConnection = $this->foreignConnection();
        $foreignConnection->beginTransaction();
        $activityConnection->beginTransaction();

        try {
            activity()->log('committed activity');
            $foreignConnection->rollBack();

            $this->assertSame(1, $this->buffer()->count());
        } finally {
            $activityConnection->commit();
        }

        $this->buffer()->flush();

        $this->assertSame(['committed activity'], Activity::query()->pluck('description')->all());
    }

    public function testTransactionOnOnlyAnotherConnectionDoesNotStageTheRow(): void
    {
        $foreignConnection = $this->foreignConnection();
        $foreignConnection->beginTransaction();

        try {
            activity()->log('independent activity');

            $this->assertTrue($this->buffer()->canFlush());
            $this->buffer()->flush();
            $this->assertSame(1, Activity::query()->count());
        } finally {
            $foreignConnection->rollBack();
        }
    }

    public function testSequenceOrderSurvivesNestedTransactionResolution(): void
    {
        activity()->log('before transaction');
        $connection = $this->activityConnection();
        $connection->beginTransaction();

        try {
            activity()->log('outer before savepoint');
            $connection->beginTransaction();
            activity()->log('inside savepoint');
            $connection->afterCommit(function (): void {
                $this->assertTrue($this->buffer()->canFlush());
                $this->buffer()->flush();
                $this->assertSame(['before transaction'], Activity::query()->pluck('description')->all());
                $this->assertFalse($this->buffer()->canFlush());
            });
            $connection->commit();
            activity()->log('outer after savepoint');
        } finally {
            $connection->commit();
        }

        activity()->log('after transaction');
        $this->buffer()->flush();

        $this->assertSame([
            'before transaction',
            'outer before savepoint',
            'inside savepoint',
            'outer after savepoint',
            'after transaction',
        ], Activity::query()->orderBy('id')->pluck('description')->all());
    }

    public function testThresholdWaitsForEveryStagedOutcome(): void
    {
        config()->set('activity-log.buffer.batch_size', 2);
        $connection = $this->activityConnection();
        $observedRowsAfterFirstPromotion = null;
        $connection->beginTransaction();

        try {
            activity()->log('first staged activity');
            $connection->afterCommit(function () use (&$observedRowsAfterFirstPromotion): void {
                $observedRowsAfterFirstPromotion = Activity::query()->count();
            });
            activity()->log('second staged activity');
        } finally {
            $connection->commit();
        }

        $this->assertSame(0, $observedRowsAfterFirstPromotion);
        $this->assertSame(2, Activity::query()->count());
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testFlushInsideAnEarlierCommitCallbackLeavesStagedRowsUntouched(): void
    {
        $connection = $this->activityConnection();
        $connection->beginTransaction();

        try {
            $connection->afterCommit(function (): void {
                $this->buffer()->flush();
            });
            activity()->log('committed after early flush');
        } finally {
            $connection->commit();
        }

        $this->assertSame(1, $this->buffer()->count());
        $this->assertSame(0, Activity::query()->count());

        $this->buffer()->flush();

        $this->assertSame(['committed after early flush'], Activity::query()->pluck('description')->all());
    }

    public function testFlushInsideAnEarlierRollbackCallbackLeavesResolutionToTheOwnerCallback(): void
    {
        $connection = $this->activityConnection();
        $connection->beginTransaction();

        try {
            $connection->afterRollBack(function (): void {
                $this->buffer()->flush();
            });
            activity()->log('rolled back after early flush');
        } finally {
            $connection->rollBack();
        }

        $this->assertSame(0, $this->buffer()->count());
        $this->assertSame(0, Activity::query()->count());
    }

    public function testFinalizationRejectsAnOpenActivityTransactionAndIsRepeatableAfterRollback(): void
    {
        $connection = $this->activityConnection();
        $connection->beginTransaction();
        activity()->log('open transaction activity');

        try {
            ActivityBuffer::finalizeCurrent();
            $this->fail('Expected finalization to reject an open activity transaction.');
        } catch (CouldNotLogActivity $exception) {
            $this->assertSame(
                'The activity buffer cannot be flushed while its database connection has an active transaction.',
                $exception->getMessage(),
            );
        } finally {
            $connection->rollBack();
        }

        ActivityBuffer::finalizeCurrent();
        ActivityBuffer::finalizeCurrent();

        $this->assertSame(0, $this->buffer()->count());
        $this->assertSame(0, Activity::query()->count());
    }

    public function testEarlierCommitCallbackFailureDoesNotDiscardCommittedActivity(): void
    {
        config()->set('activity-log.buffer.batch_size', 1);
        $connection = $this->activityConnection();
        $failure = new RuntimeException('earlier commit callback failed');
        $connection->beginTransaction();

        $connection->afterCommit(static function () use ($failure): never {
            throw $failure;
        });
        activity()->log('committed activity');
        $thrown = null;

        try {
            $connection->commit();
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame($failure, $thrown);
        $this->assertSame(['committed activity'], Activity::query()->pluck('description')->all());
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testRollbackCallbacksStillDiscardRowsAfterAnEarlierFailure(): void
    {
        $connection = $this->activityConnection();
        $failure = new RuntimeException('earlier rollback callback failed');
        $connection->beginTransaction();
        $connection->afterRollBack(static function () use ($failure): never {
            throw $failure;
        });
        activity()->log('rolled back activity');
        $thrown = null;

        try {
            $connection->rollBack();
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        $this->assertSame($failure, $thrown);
        $this->assertSame(0, $this->buffer()->count());
        $this->assertSame(0, Activity::query()->count());
    }

    public function testThresholdAndRemainderUseBoundedInsertStatements(): void
    {
        $statements = 0;
        Activity::addGlobalScope('track-statements', static function (EloquentBuilder $builder) use (&$statements): void {
            $builder->getQuery()->beforeQuery(static function () use (&$statements): void {
                ++$statements;
            });
        });
        config()->set('activity-log.buffer.batch_size', 2);
        $connection = $this->activityConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            foreach (range(1, 5) as $index) {
                activity()->log("activity {$index}");
            }

            $this->buffer()->flush();
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $inserts = array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_starts_with(
                strtolower($query['query']),
                'insert into "activity_log"',
            ),
        ));

        $this->assertCount(3, $inserts);
        $this->assertSame(3, $statements);
        $this->assertSame([
            'activity 1',
            'activity 2',
            'activity 3',
            'activity 4',
            'activity 5',
        ], Activity::query()->orderBy('id')->pluck('description')->all());
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testAdjacentColumnShapesPreserveInsertionOrderAndDatabaseDefaults(): void
    {
        Schema::table('activity_log', static function (Blueprint $table): void {
            $table->string('extra')->default('database default');
        });
        config()->set('activity-log.buffer.batch_size', 10);
        $connection = $this->activityConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            activity()->log('default shape before');
            activity()
                ->tap(static function (Activity $activity): void {
                    $activity->setAttribute('extra', 'explicit value');
                })
                ->log('explicit shape');
            activity()->log('default shape after');
            $this->buffer()->flush();
            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $inserts = array_values(array_filter(
            $queries,
            static fn (array $query): bool => str_starts_with(
                strtolower($query['query']),
                'insert into "activity_log"',
            ),
        ));
        $rows = Activity::query()
            ->orderBy('id')
            ->toBase()
            ->get(['description', 'extra']);

        $this->assertCount(3, $inserts);
        $this->assertSame([
            ['description' => 'default shape before', 'extra' => 'database default'],
            ['description' => 'explicit shape', 'extra' => 'explicit value'],
            ['description' => 'default shape after', 'extra' => 'database default'],
        ], $rows->map(static fn (object $row): array => (array) $row)->all());
    }

    public function testModelsWithoutTimestampsDoNotGainBufferTimestamps(): void
    {
        config()->set('activity-log.activity_model', ActivityLogWithoutTimestamps::class);

        activity()->log('without timestamps');
        $this->buffer()->flush();

        $row = Activity::query()->toBase()->first();
        $this->assertNotNull($row);
        $this->assertNull($row->created_at);
        $this->assertNull($row->updated_at);
    }

    public function testRenamedAndDisabledTimestampColumnsMatchImmediatePersistence(): void
    {
        Schema::table('activity_log', static function (Blueprint $table): void {
            $table->timestamp('logged_at')->nullable();
        });
        config()->set('activity-log.activity_model', ActivityLogCreatedAtOnly::class);

        activity()->log('custom timestamps');
        $this->buffer()->flush();

        $row = Activity::query()->toBase()->first();
        $this->assertNotNull($row);
        $this->assertNotNull($row->logged_at);
        $this->assertNull($row->created_at);
        $this->assertNull($row->updated_at);
    }

    public function testFlushWritesToTheConnectionSelectedWhenBuffering(): void
    {
        DB::usingConnection('custom_connection_name', function (): void {
            $this->migrateActivityLogTable();
            activity()->log('scoped database');
        });

        $this->buffer()->flush();

        $this->assertSame(0, Activity::query()->count());
        $this->assertSame(['scoped database'], $this->foreignConnection()->table('activity_log')->pluck('description')->all());
    }

    public function testBufferedBinaryValuesUseBinaryBindings(): void
    {
        Schema::table('activity_log', static function (Blueprint $table): void {
            $table->binary('token')->nullable();
        });

        $activity = new Activity;
        $activity->mergeCasts(['token' => AsBinary::class . ':uuid']);
        $activity->setAttribute('description', 'binary value');
        $activity->setAttribute('token', '00112233-4455-6677-8899-aabbccddeeff');
        $this->buffer()->add($activity);
        $this->buffer()->flush();

        $row = $this->activityConnection()->selectOne('select typeof(token) as storage, hex(token) as value from activity_log');
        $this->assertSame('blob', $row->storage);
        $this->assertSame('00112233445566778899AABBCCDDEEFF', $row->value);
    }

    public function testChangingTheBufferedPersistenceTargetIsRejected(): void
    {
        try {
            activity()
                ->tap(static function (Activity $activity): void {
                    $activity->setTable('users');
                })
                ->log('changed target');
            $this->fail('Expected a changed buffer target to be rejected.');
        } catch (InvalidConfiguration $exception) {
            $this->assertSame(
                'Buffered activity [Hypervel\ActivityLog\Models\Activity] targets '
                . 'connection [sqlite] and table [users], but this buffer owns connection [sqlite] '
                . 'and table [activity_log].',
                $exception->getMessage(),
            );
        }

        $this->assertSame(0, $this->buffer()->count());
        $this->assertSame(0, Activity::query()->count());
    }

    public function testFailedInsertDiscardsTheAttemptedBatchAndPreservesLaterRows(): void
    {
        config()->set('activity-log.buffer.batch_size', 1);
        $this->activityConnection()->statement(<<<'SQL'
            CREATE TRIGGER fail_activity_insert
            BEFORE INSERT ON activity_log
            WHEN NEW.description = 'failing activity'
            BEGIN
                SELECT RAISE(FAIL, 'buffer insert failed');
            END
            SQL);

        try {
            activity()->log('failing activity');
            $this->fail('Expected the buffered insert to fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('buffer insert failed', $exception->getMessage());
        }

        $this->assertSame(0, $this->buffer()->count());
        activity()->log('later activity');

        $this->assertSame(['later activity'], Activity::query()->pluck('description')->all());
        $this->buffer()->flush();
        $this->assertSame(['later activity'], Activity::query()->pluck('description')->all());
    }

    public function testFailureInALaterShapeRollsBackAndDiscardsTheWholeAttemptedBatch(): void
    {
        Schema::table('activity_log', static function (Blueprint $table): void {
            $table->string('extra')->nullable();
        });
        config()->set('activity-log.buffer.batch_size', 2);
        $this->activityConnection()->statement(<<<'SQL'
            CREATE TRIGGER fail_later_activity_shape
            BEFORE INSERT ON activity_log
            WHEN NEW.description = 'failing second shape'
            BEGIN
                SELECT RAISE(FAIL, 'later shape failed');
            END
            SQL);

        activity()->log('first shape');

        try {
            activity()
                ->tap(static function (Activity $activity): void {
                    $activity->setAttribute('extra', 'different shape');
                })
                ->log('failing second shape');
            $this->fail('Expected the later shape insert to fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('later shape failed', $exception->getMessage());
        }

        $this->assertSame(0, Activity::query()->count());
        $this->assertSame(0, $this->buffer()->count());
        activity()->log('unrelated tail');
        $this->buffer()->flush();

        $this->assertSame(['unrelated tail'], Activity::query()->pluck('description')->all());
    }

    public function testFalseInsertFailsClosedAndIsNeverRetried(): void
    {
        $activity = Double::for(new Activity)->passthru();
        $activity->timestamps = false;
        $activity->setConnection('sqlite');
        $activity->setRawAttributes(['description' => 'false insert']);
        $eloquentBuilder = Double::for(EloquentBuilder::class)->strict();
        $queryBuilder = Double::for(QueryBuilder::class)->strict();
        $activity->expects('newQuery')->returns($eloquentBuilder);
        $eloquentBuilder->expects('toBase')->returns($queryBuilder);
        $queryBuilder->expects('insert')->returns(false);

        $configuration = Double::for(ActivityLogConfiguration::class)->strict();
        $configuration->expects('activityModelInstance')->returns($activity);
        $configuration->expects('bufferBatchSize')->returns(1);
        $buffer = new ActivityBuffer($configuration);

        try {
            $buffer->add($activity);
            $this->fail('Expected a false insert result to fail closed.');
        } catch (CouldNotLogActivity $exception) {
            $this->assertSame('Could not persist the activity.', $exception->getMessage());
        }

        $this->assertSame(0, $buffer->count());
        $buffer->flush();
        $this->assertSame(0, $buffer->count());
    }

    public function testInternalCommitCallbackCanAddWorkWithoutSeeingTheClaimedBatch(): void
    {
        $connection = $this->activityConnection();
        $registered = false;
        $callbackTransactionLevel = null;
        $claimedRowsVisibleToCallback = null;
        $connection->beforeExecuting(function (string $query) use (
            $connection,
            &$registered,
            &$callbackTransactionLevel,
            &$claimedRowsVisibleToCallback,
        ): void {
            if ($registered
                || ! str_starts_with(strtolower($query), 'insert into "activity_log"')) {
                return;
            }

            $registered = true;
            $connection->afterCommit(function () use (
                $connection,
                &$callbackTransactionLevel,
                &$claimedRowsVisibleToCallback,
            ): void {
                $callbackTransactionLevel = $connection->transactionLevel();
                $claimedRowsVisibleToCallback = Activity::query()->pluck('description')->all();

                activity()->log('reentrant callback activity');
            });
        });

        try {
            activity()->log('claimed activity');
            $this->buffer()->flush();
        } finally {
            $connection->clearBeforeExecutingCallbacks();
        }

        $this->assertSame(0, $callbackTransactionLevel);
        $this->assertSame(['claimed activity'], $claimedRowsVisibleToCallback);
        $this->assertSame([
            'claimed activity',
            'reentrant callback activity',
        ], Activity::query()->orderBy('id')->pluck('description')->all());
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testThresholdReentryCannotReselectTheClaimedBatch(): void
    {
        // A batch size of one re-enters flushBatch() while its caller is still on
        // the stack, so the in-flight sequence must already have been claimed.
        config()->set('activity-log.buffer.batch_size', 1);
        $connection = $this->activityConnection();
        $registered = false;
        $connection->beforeExecuting(function (string $query) use ($connection, &$registered): void {
            if ($registered
                || ! str_starts_with(strtolower($query), 'insert into "activity_log"')) {
                return;
            }

            // Re-arming on the nested insert would create an intentional,
            // unbounded feedback loop rather than bounded re-entry.
            $registered = true;
            $connection->afterCommit(static function (): void {
                activity()->log('nested threshold activity');
            });
        });

        try {
            activity()->log('claimed threshold activity');
        } finally {
            $connection->clearBeforeExecutingCallbacks();
        }

        $this->assertSame([
            'claimed threshold activity',
            'nested threshold activity',
        ], Activity::query()->orderBy('id')->pluck('description')->all());
        $this->assertSame(0, $this->buffer()->count());
    }

    public function testFailedPostCommitFlushLeavesDomainWorkCommitted(): void
    {
        $connection = $this->activityConnection();
        $connection->transaction(static function (): void {
            Article::query()->create(['name' => 'committed domain row']);
            activity()->log('post-commit failure');
        });
        $connection->statement(<<<'SQL'
            CREATE TRIGGER fail_post_commit_activity
            BEFORE INSERT ON activity_log
            WHEN NEW.description = 'post-commit failure'
            BEGIN
                SELECT RAISE(FAIL, 'post-commit activity failed');
            END
            SQL);

        try {
            ActivityBuffer::finalizeCurrent();
            $this->fail('Expected the post-commit activity insert to fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('post-commit activity failed', $exception->getMessage());
        }

        $this->assertSame(1, Article::query()->where('name', 'committed domain row')->count());
        $this->assertSame(0, Activity::query()->count());
        $this->assertSame(0, $this->buffer()->count());
    }

    /**
     * Get the current scoped activity buffer.
     */
    protected function buffer(): ActivityBuffer
    {
        return $this->app->make(ActivityBuffer::class);
    }

    /**
     * Get the activity model connection.
     */
    protected function activityConnection(): Connection
    {
        return (new Activity)->getConnection();
    }

    /**
     * Get the separate fixture connection.
     */
    protected function foreignConnection(): Connection
    {
        return (new Activity)->setConnection('custom_connection_name')->getConnection();
    }
}

class ActivityLogWithoutTimestamps extends Activity
{
    public bool $timestamps = false;
}

class ActivityLogCreatedAtOnly extends Activity
{
    public const ?string CREATED_AT = 'logged_at';

    public const ?string UPDATED_AT = null;
}

class UuidActivityLog extends Activity
{
    use HasUuids;

    protected ?string $table = 'uuid_activity_log';
}
