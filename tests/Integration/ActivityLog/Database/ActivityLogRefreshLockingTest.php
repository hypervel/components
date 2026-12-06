<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ActivityLog\Database;

use Hypervel\ActivityLog\ActivityLogServiceProvider;
use Hypervel\ActivityLog\Models\Activity;
use Hypervel\ActivityLog\Models\Concerns\LogsActivity;
use Hypervel\ActivityLog\Support\LogOptions;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Connection;
use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Eloquent\Attributes\Unguarded;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\ActivityLog\Fixtures\InteractsWithActivityLogDatabases;
use RuntimeException;
use Swoole\Coroutine\Channel;

use function dirname;
use function Hypervel\Coroutine\parallel;
use function ltrim;
use function str_contains;
use function str_starts_with;
use function strtolower;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
class ActivityLogRefreshLockingTest extends TestCase
{
    use InteractsWithActivityLogDatabases;

    /**
     * Get the package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [ActivityLogServiceProvider::class];
    }

    public function testRefreshReadsTheWritingStatementWhileASecondWriterWaits(): void
    {
        $database = $this->app->make(DatabaseManager::class);
        $primary = $database->connection();
        $primaryName = $primary->getName();
        $driver = $primary->getDriverName();
        $table = 'activity_log_refresh_lock';
        $competitorName = 'activity_log_competitor';
        config(["database.connections.{$competitorName}" => $primary->getConfig()]);
        $competitor = $database->connection($competitorName);

        $this->assertInstanceOf(Connection::class, $primary);
        $this->assertInstanceOf(Connection::class, $competitor);
        $this->assertActivityLogDatabaseEngine($primary, $driver);
        $this->assertActivityLogDatabaseEngine($competitor, $driver);

        $schema = $primary->getSchemaBuilder();
        $schema->dropIfExists($table);

        $migration = require dirname(__DIR__, 4)
            . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php';

        try {
            $migration->up();
            $schema->create($table, static function (Blueprint $table): void {
                $table->id();
                $table->string('name');
            });

            $subject = new RefreshLockingArticle;
            $subject->setConnection($primaryName);
            $subject->setTable($table);
            $subject->setAttribute('name', 'initial value');
            RefreshLockingArticle::withoutEvents(
                static fn (): bool => $subject->save(),
            );

            $statementCompleted = new Channel(1);
            $competitorAttempting = new Channel(1);
            $competitorFinished = new Channel(1);
            $listenerRan = false;
            $competitorFinishedBeforeRefresh = null;
            $primary->listen(function (QueryExecuted $event) use (
                $primaryName,
                $table,
                $statementCompleted,
                $competitorAttempting,
                $competitorFinished,
                &$listenerRan,
                &$competitorFinishedBeforeRefresh,
            ): void {
                if ($listenerRan
                    || $event->connectionName !== $primaryName
                    || ! str_starts_with(strtolower(ltrim($event->sql)), 'update ')
                    || ! str_contains(strtolower($event->sql), strtolower($table))) {
                    return;
                }

                $listenerRan = true;
                $statementCompleted->push(true);

                if ($competitorAttempting->pop(2.0) !== true) {
                    throw new RuntimeException('The competing writer did not start.');
                }

                $competitorFinishedBeforeRefresh = $competitorFinished->pop(0.001) !== false;
            });

            parallel([
                'primary' => function () use ($primary, $subject): void {
                    $primary->transaction(static function () use ($subject): void {
                        $subject->setAttribute('name', 'first writer');
                        $subject->save();
                    });
                },
                'competitor' => function () use (
                    $competitor,
                    $table,
                    $subject,
                    $statementCompleted,
                    $competitorAttempting,
                    $competitorFinished,
                ): void {
                    if ($statementCompleted->pop(2.0) !== true) {
                        throw new RuntimeException('The first update statement did not complete.');
                    }

                    $competitor->beforeExecuting(static function (string $sql) use ($competitorAttempting): void {
                        if (str_starts_with(strtolower(ltrim($sql)), 'update ')) {
                            $competitorAttempting->push(true);
                        }
                    });
                    $competitor->table($table)
                        ->where('id', $subject->getKey())
                        ->update(['name' => 'second writer']);
                    $competitorFinished->push(true);
                },
            ]);

            $activity = Activity::query()->firstOrFail();

            $this->assertTrue($listenerRan);
            $this->assertFalse($competitorFinishedBeforeRefresh);
            $this->assertSame(
                'second writer',
                $competitor->table($table)->where('id', $subject->getKey())->value('name'),
            );
            $this->assertSame(
                'first writer',
                $activity->attribute_changes['attributes']['name'],
            );
            $this->assertSame(
                'initial value',
                $activity->attribute_changes['old']['name'],
            );
        } finally {
            $schema->dropIfExists($table);
            $migration->down();
            $database->purge($competitorName);
        }
    }
}

#[Unguarded]
class RefreshLockingArticle extends Model
{
    use LogsActivity;

    public bool $timestamps = false;

    /**
     * Get the activity logging options for this model.
     */
    public function getActivityLogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->refreshBeforeLogging();
    }
}
