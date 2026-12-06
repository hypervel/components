<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Support;

use Hypervel\ActivityLog\Actions\LogActivityAction;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\ActivityBuffer;
use Hypervel\ActivityLog\Support\LogOptions;
use Hypervel\Database\QueryException;
use Hypervel\Support\Facades\DB;
use Hypervel\Tests\ActivityLog\Models\Article;
use Hypervel\Tests\ActivityLog\Models\CustomDatabaseConnectionOnActivityModel;
use Hypervel\Tests\ActivityLog\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class ActivityTransactionsTest extends TestCase
{
    public function testDoesNotBufferRolledBackActivitiesEvenOnTheSameConnection(): void
    {
        config()->set('activity-log.buffer.enabled', true);
        DB::beginTransaction();
        $article = Article::create(['name' => 'rolled back']);
        activity()->performedOn($article)->log('created');
        DB::rollBack();

        ActivityBuffer::finalizeCurrent();
        $this->assertNull($article->fresh());
        $this->assertSame(0, Activity::query()->count());
    }

    public function testBufferedActivityBecomesEligibleToFlushAfterTheOutermostActivityTransactionCommits(): void
    {
        config()->set('activity-log.buffer.enabled', true);
        DB::beginTransaction();
        DB::beginTransaction();
        $article = Article::create(['name' => 'committed']);
        $activity = activity()->performedOn($article)->log('created');
        DB::commit();

        $buffer = $this->app->make(ActivityBuffer::class);
        $this->assertSame(0, Activity::query()->count());
        $this->assertFalse($activity->exists);
        $this->assertNull($activity->getKey());
        $this->assertSame(1, $buffer->count());
        $this->assertFalse($buffer->canFlush());

        DB::commit();
        $this->assertSame(1, $buffer->count());
        $this->assertTrue($buffer->canFlush());
        $buffer->flush();

        $saved = Activity::query()->sole();
        $this->assertSame('created', $saved->description);
        $this->assertSame($article->getKey(), $saved->subject_id);
        $this->assertSame('committed', $article->fresh()->name);
    }

    public function testDiscardsACommittedSavepointWhenItsOuterTransactionRollsBack(): void
    {
        config()->set('activity-log.buffer.enabled', true);
        DB::beginTransaction();
        DB::beginTransaction();
        $article = Article::create(['name' => 'rolled back']);
        activity()->performedOn($article)->log('created');
        DB::commit();
        DB::rollBack();

        ActivityBuffer::finalizeCurrent();
        $this->assertNull($article->fresh());
        $this->assertSame(0, Activity::query()->count());
    }

    public function testDiscardsARolledBackSavepointWithoutDiscardingTheOuterActivity(): void
    {
        config()->set('activity-log.buffer.enabled', true);
        $article = Article::query()->firstOrFail();
        DB::beginTransaction();
        $article->update(['name' => 'outer']);
        activity()->performedOn($article)->log('outer');
        DB::beginTransaction();
        $article->update(['name' => 'inner']);
        activity()->performedOn($article)->log('inner');
        DB::rollBack();

        $this->assertSame(1, DB::transactionLevel());
        $this->assertSame(1, $this->app->make(ActivityBuffer::class)->count());
        DB::commit();
        ActivityBuffer::finalizeCurrent();

        $this->assertSame('outer', $article->fresh()->name);
        $this->assertSame('outer', Activity::query()->sole()->description);
    }

    public function testDiscardsCommittedDescendantsOfARolledBackSavepoint(): void
    {
        config()->set('activity-log.buffer.enabled', true);
        $article = Article::query()->firstOrFail();
        DB::beginTransaction();
        activity()->performedOn($article)->log('outer');
        DB::beginTransaction();
        DB::beginTransaction();
        activity()->performedOn($article)->log('inner');
        DB::commit();
        DB::rollBack();
        DB::commit();

        ActivityBuffer::finalizeCurrent();
        $this->assertSame('outer', Activity::query()->sole()->description);
    }

    public function testWaitsForTheActivityConnectionWhenAnotherConnectionCommitsFirst(): void
    {
        config()->set('activity-log.buffer.enabled', true);
        $subject = Article::query()->firstOrFail();
        DB::beginTransaction();
        $other = DB::connection('custom_connection_name');
        $other->beginTransaction();
        activity()->performedOn($subject)->log('rolled back');
        $other->commit();

        $buffer = $this->app->make(ActivityBuffer::class);
        $this->assertSame(1, $buffer->count());
        $this->assertFalse($buffer->canFlush());
        DB::rollBack();
        $buffer->flush();
        $this->assertSame(0, $buffer->count());
        $this->assertSame(0, Activity::query()->count());
    }

    public function testCanFlushAfterTheActivityConnectionCommitsWhileAnUnrelatedTransactionRemainsOpen(): void
    {
        config()->set('activity-log.buffer.enabled', true);
        $subject = Article::query()->firstOrFail();
        DB::beginTransaction();
        $other = DB::connection('custom_connection_name');
        $other->beginTransaction();
        activity()->performedOn($subject)->log('committed');
        DB::commit();
        ActivityBuffer::finalizeCurrent();

        $this->assertSame('committed', Activity::query()->sole()->description);
        $other->rollBack();
        $this->assertSame(1, Activity::query()->count());
    }

    public function testUsesTheActivityConnectionWhenItIsNotTheDefaultConnection(): void
    {
        DB::usingConnection('custom_connection_name', fn () => $this->setUpDatabase());
        config()->set([
            'activity-log.activity_model' => CustomDatabaseConnectionOnActivityModel::class,
            'activity-log.buffer.enabled' => true,
        ]);
        $article = Article::on('custom_connection_name')->firstOrFail();
        $connection = $article->getConnection();
        $connection->beginTransaction();
        $article->update(['name' => 'rolled back']);
        activity()->performedOn($article)->log('updated');
        $connection->rollBack();

        ActivityBuffer::finalizeCurrent();
        $this->assertNotSame('rolled back', $article->fresh()->name);
        $this->assertSame(0, CustomDatabaseConnectionOnActivityModel::query()->count());
    }

    public function testKeepsUnbufferedActivitiesOnTheSameConnectionInsideTheSubjectTransaction(): void
    {
        DB::beginTransaction();
        $article = Article::create(['name' => 'rolled back']);
        $activity = activity()->performedOn($article)->log('created');
        $this->assertTrue($activity->exists);
        $this->assertSame(1, Activity::query()->count());
        DB::rollBack();

        $this->assertNull($article->fresh());
        $this->assertSame(0, Activity::query()->count());
    }

    public function testSavesImmediatelyWhenTheSubjectIsNotInATransaction(): void
    {
        $activity = activity()->performedOn(Article::query()->firstOrFail())->log('immediate');

        $this->assertTrue($activity->exists);
        $this->assertSame($activity->getKey(), Activity::query()->sole()->getKey());
    }

    // REMOVED: Spatie defers cross-connection writes until the subject commits.
    // A subject transaction does not own Hypervel's activity connection or its savepoints.
    #[TestWith([false])]
    #[TestWith([true])]
    public function testSeparateActivityConnectionIsIndependentOfTheSubjectTransaction(bool $buffered): void
    {
        DB::usingConnection('custom_connection_name', fn () => $this->migrateActivityLogTable());
        config()->set([
            'activity-log.activity_model' => CustomDatabaseConnectionOnActivityModel::class,
            'activity-log.buffer.enabled' => $buffered,
        ]);

        DB::beginTransaction();
        $article = Article::create(['name' => 'rolled back']);
        activity()->performedOn($article)->log('with subject');
        ActivityBuffer::finalizeCurrent();
        DB::rollBack();

        $this->assertNull($article->fresh());
        $this->assertSame('with subject', CustomDatabaseConnectionOnActivityModel::query()->sole()->description);
    }

    public function testDoesNotInferASubjectTransactionForActivitiesWithoutASubject(): void
    {
        DB::usingConnection('custom_connection_name', fn () => $this->migrateActivityLogTable());
        config()->set('activity-log.activity_model', CustomDatabaseConnectionOnActivityModel::class);
        DB::beginTransaction();
        $activity = activity()->log('attempted operation');
        DB::rollBack();

        $this->assertTrue($activity->exists);
        $this->assertSame('attempted operation', CustomDatabaseConnectionOnActivityModel::query()->sole()->description);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCapturesAttributesAndTimestampsAfterHooksRunInsteadOfAtCommitTime(bool $buffered): void
    {
        config()->set('activity-log.buffer.enabled', $buffered);
        $now = $this->freezeTime();
        $calls = 0;
        LogActivityAction::beforeLogging(static function (Activity $activity) use (&$calls): void {
            ++$calls;
            $activity->properties = $activity->properties->put('source', 'request');
        });
        DB::beginTransaction();
        $activity = activity()->performedOn(Article::query()->firstOrFail())
            ->withChanges(['attributes' => ['name' => 'original']])->log('original');
        $activity->description = 'mutated';
        $activity->properties = $activity->properties->put('source', 'mutated');
        $activity->attribute_changes = ['attributes' => ['name' => 'mutated']];
        $this->travel(1)->minute();
        DB::commit();
        ActivityBuffer::finalizeCurrent();

        $saved = Activity::query()->sole();
        $this->assertSame('original', $saved->description);
        $this->assertSame(['source' => 'request'], $saved->properties->all());
        $this->assertSame(['attributes' => ['name' => 'original']], $saved->attribute_changes->all());
        $this->assertSame($now->toDateTimeString(), $saved->created_at->toDateTimeString());
        $this->assertSame(1, $calls);
    }

    #[TestWith(['created'])]
    #[TestWith(['updated'])]
    #[TestWith(['deleted'])]
    public function testDiscardsAutomaticModelEventLogsAfterRollback(string $event): void
    {
        config()->set('activity-log.buffer.enabled', true);
        $article = new class extends Article {
            use LogsActivity;

            public function getActivityLogOptions(): LogOptions
            {
                return LogOptions::defaults()->logAll();
            }
        };
        $article->disableLogging();
        $article->name = 'original';
        $article->save();
        $article->enableLogging();
        DB::beginTransaction();
        match ($event) {
            'created' => $article->replicate()->save(),
            'updated' => $article->update(['name' => 'updated']),
            'deleted' => $article->delete(),
        };
        $this->assertSame(1, $this->app->make(ActivityBuffer::class)->count());
        DB::rollBack();
        ActivityBuffer::finalizeCurrent();

        $this->assertSame('original', Article::query()->findOrFail($article->getKey())->name);
        $this->assertSame(0, Activity::query()->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPreservesLoggingOrderAcrossCommittedAndRolledBackSavepoints(bool $buffered): void
    {
        config()->set('activity-log.buffer.enabled', $buffered);
        $buffer = $this->app->make(ActivityBuffer::class);
        $article = Article::query()->firstOrFail();
        activity()->log('before transaction');
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            activity()->performedOn($article)->log('outer before savepoint');
            $connection->beginTransaction();
            activity()->performedOn($article)->log('inside savepoint');
            if ($buffered) {
                $connection->afterCommit(function () use ($buffer): void {
                    $this->assertTrue($buffer->canFlush());
                    $buffer->flush();
                    $this->assertSame(['before transaction'], Activity::query()->pluck('description')->all());
                    $this->assertFalse($buffer->canFlush());
                });
            }
            $connection->commit();
            $connection->beginTransaction();
            activity()->performedOn($article)->log('discarded');
            $connection->rollBack();
            activity()->performedOn($article)->log('outer after savepoint');
        } finally {
            $connection->commit();
        }

        activity()->log('after transaction');
        $buffer->flush();

        $this->assertSame([
            'before transaction',
            'outer before savepoint',
            'inside savepoint',
            'outer after savepoint',
            'after transaction',
        ], Activity::query()->orderBy('id')->pluck('description')->all());
    }

    public function testLeavesTheSubjectCommittedIfSavingToTheActivityDatabaseFails(): void
    {
        config()->set('activity-log.buffer.enabled', true);
        $connection = DB::connection();
        $connection->transaction(static function (): void {
            $article = Article::query()->create(['name' => 'committed domain row']);
            activity()->performedOn($article)->log('post-commit failure');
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
        $this->assertSame(0, $this->app->make(ActivityBuffer::class)->count());
    }

    public function testRespectsActivitiesWithTimestampsDisabled(): void
    {
        DB::beginTransaction();
        $activity = activity()->performedOn(Article::query()->firstOrFail())
            ->tap(static fn (Activity $activity) => $activity->timestamps = false)->log('without timestamps');
        DB::commit();

        $this->assertSame($activity->getKey(), Activity::query()->sole()->getKey());
        $this->assertNull($activity->created_at);
        $this->assertNull($activity->updated_at);
    }
}
