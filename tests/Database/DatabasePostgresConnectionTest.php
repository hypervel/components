<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use DateTimeImmutable;
use Hypervel\Database\ConnectionResolverInterface;
use Hypervel\Database\Eloquent\Builder as EloquentBuilder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\PostgresConnection;
use Hypervel\Database\Query\Builder as QueryBuilder;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class DatabasePostgresConnectionTest extends TestCase
{
    use VerifiesDoubles;

    public function testBooleanBindingsAreStringifiedWhenUsingEmulatedPrepares(): void
    {
        $connection = $this->newConnection(emulatePrepares: true);

        $bindings = $connection->prepareBindings([
            'published' => true,
            'archived' => false,
            'created_at' => new DateTimeImmutable('2026-03-21 04:00:00'),
        ]);

        $this->assertSame([
            'published' => 'true',
            'archived' => 'false',
            'created_at' => '2026-03-21 04:00:00',
        ], $bindings);
    }

    public function testBooleanBindingsAreStringifiedWhenUsingTruthyEmulatedPreparesOption(): void
    {
        $connection = $this->newConnection(emulatePrepares: 1);

        $this->assertSame(['true', 'false'], $connection->prepareBindings([true, false]));
    }

    public function testBooleanBindingsUseDefaultIntegerConversionWhenNotUsingEmulatedPrepares(): void
    {
        $connection = $this->newConnection(emulatePrepares: false);

        $bindings = $connection->prepareBindings([
            'published' => true,
            'archived' => false,
            'created_at' => new DateTimeImmutable('2026-03-21 04:00:00'),
        ]);

        $this->assertSame([
            'published' => 1,
            'archived' => 0,
            'created_at' => '2026-03-21 04:00:00',
        ], $bindings);
    }

    public function testBooleanBindingsFollowTheEmulatePreparesSetting(): void
    {
        $connection = fn (array $config) => new PostgresConnection(new DatabasePostgresConnectionPdoStub, 'test_db', '', ['name' => 'test', 'driver' => 'pgsql'] + $config);

        $this->assertSame([1, 0], $connection([])->prepareBindings([true, false]));
        $this->assertSame(['true', 'false'], $connection(['emulate_prepares' => true])->prepareBindings([true, false]));
        $this->assertSame([1, 0], $connection(['emulate_prepares' => false])->prepareBindings([true, false]));
        $this->assertSame([1, 0], $connection([
            'emulate_prepares' => true,
            'options' => [PDO::ATTR_EMULATE_PREPARES => false],
        ])->prepareBindings([true, false]));
    }

    public function testBooleanBindingsUseReadPdoConfigWhenReadConnectionIsActive(): void
    {
        $connection = $this->newConnection(emulatePrepares: false);
        $connection->setReadPdoConfig([
            'options' => [
                PDO::ATTR_EMULATE_PREPARES => true,
            ],
        ]);
        $connection->setReadWriteType('read');

        $this->assertSame(['true', 'false'], $connection->prepareBindings([true, false]));
    }

    // REMOVED: Direct PDO configuration; use a separate named connection for that endpoint.

    public function testPrepareBindingsUsesWriteConnectionConfiguration(): void
    {
        $connection = $this->newConnection(emulatePrepares: true);
        $connection->setReadPdoConfig([
            'options' => [
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        ]);
        $connection->setReadWriteType('write');

        $this->assertSame(['true', 'false'], $connection->prepareBindings([true, false]));
    }

    public function testEscapeUsesPostgresBooleanLiterals(): void
    {
        $connection = $this->newConnection(emulatePrepares: true);

        $this->assertSame('true', $connection->escape(true));
        $this->assertSame('false', $connection->escape(false));
    }

    #[DataProvider('commitIdWaitStatuses')]
    public function testWaitingForACommitIdUsesOnlyTheReadConnection(string $status, ?bool $immediateResult, bool $expected): void
    {
        $readPdo = $this->commitIdReadPdo('19.0');
        $readPdo->expects('prepare')
            ->with("wait for lsn '0/16B3748' with (timeout '5s', no_throw)")
            ->returns($this->commitIdStatement($status));

        if ($immediateResult !== null) {
            $readPdo->expects('prepare')
                ->with('select case when pg_is_in_recovery() then pg_last_wal_replay_lsn() else pg_current_wal_insert_lsn() end >= ?::pg_lsn')
                ->returns($this->commitIdStatement($immediateResult));
        }

        $this->assertSame($expected, $this->newCommitIdConnection($readPdo)->hasCommitId('0/16B3748', 5));
    }

    /**
     * Provide WAIT FOR LSN statuses and the resulting commit ID checks.
     *
     * @return array<string, array{0: string, 1: null|bool, 2: bool}>
     */
    public static function commitIdWaitStatuses(): array
    {
        return [
            'success' => ['success', null, true],
            'timeout' => ['timeout', null, false],
            'primary' => ['not in recovery', true, true],
        ];
    }

    public function testWaitingForACommitIdRequiresPostgres19OnTheReadConnection(): void
    {
        $readPdo = $this->commitIdReadPdo('18.4');
        $readPdo->expects('prepare')->never();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PostgreSQL 19 or newer is required.');

        $this->newCommitIdConnection($readPdo)->hasCommitId('0/16B3748', 5);
    }

    public function testFullTextLanguageCheckUsesReadPdoForReads(): void
    {
        $pg19 = $this->newCommitIdConnection($this->commitIdReadPdo('19.0'));
        $pg17 = $this->newCommitIdConnection($this->commitIdReadPdo('17.6'));

        $query = $pg19->table('articles')->whereFullText('body', 'term', ['language' => 'polish']);
        $this->assertSame(
            'select * from "articles" where (to_tsvector(\'polish\', "body")) @@ plainto_tsquery(\'polish\', ?)',
            $query->toSql()
        );
        $this->assertSame(
            'select exists(select * from "articles" where (to_tsvector(\'polish\', "body")) @@ plainto_tsquery(\'polish\', ?)) as "exists"',
            $pg19->getQueryGrammar()->compileExists($query)
        );

        $this->assertSame(
            'select * from "articles" where (to_tsvector(\'english\', "body")) @@ plainto_tsquery(\'english\', ?)',
            $pg17->table('articles')->whereFullText('body', 'term', ['language' => 'polish'])->toSql()
        );
    }

    public function testFullTextLanguageCheckUsesWritePdoForWritesAndForcedWriterQueries(): void
    {
        $writePdo = Double::for(PDO::class)->strict();
        $writePdo->allows('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->returns('19.0');

        $statement = Double::for(PDOStatement::class)->strict();
        $statement->allows('setFetchMode')->returns(true);
        $statement->allows('bindValue')->returns(true);
        $statement->allows('execute')->returns(true);
        $statement->allows('fetchAll')->returns([]);
        $statement->allows('rowCount')->returns(1);
        $writePdo->allows('prepare')->returns($statement);

        $connection = (new PostgresConnection($writePdo, 'test_db', '', ['name' => 'pgsql', 'driver' => 'pgsql']))
            ->setReadPdo(fn () => $this->fail('The read connection was used.'));

        $nestedFilter = fn (EloquentBuilder|QueryBuilder $query) => $query->whereIn(
            'posts.id',
            fn (QueryBuilder $sub) => $sub->select('id')->from('articles')->whereFullText('body', 'term', ['language' => 'polish'])
        );

        $this->assertStringContainsString(
            "to_tsvector('polish', \"body\")",
            $connection->table('posts')->useWritePdo()->where($nestedFilter)->toSql()
        );
        $this->assertStringContainsString(
            "to_tsvector('polish', \"body\")",
            $connection->table('posts')->useWritePdo()->select('id')
                ->unionAll(fn (QueryBuilder $union) => $union->select('id')->from('posts')->where($nestedFilter))
                ->toSql()
        );
        $this->assertStringContainsString(
            "to_tsvector('polish', \"body\")",
            $connection->table('posts')->useWritePdo()
                ->join('articles', fn ($join) => $join->on('articles.post_id', '=', 'posts.id')->where($nestedFilter))
                ->toSql()
        );

        $archive = $connection->table('archive')->select('id')
            ->whereFullText('body', 'term', ['language' => 'polish'])->limit(10);
        $this->assertStringContainsString(
            "to_tsvector('polish', \"body\")",
            $connection->table('posts')->select('id')->unionAll($archive)->useWritePdo()->forPageAfterId(5, 10)->toSql()
        );

        $paged = $connection->table('posts')->select('id')->unionAll($archive)->forPageAfterId(5, 10);
        $this->assertStringContainsString(
            "to_tsvector('polish', \"body\")",
            $connection->table('posts')->useWritePdo()->fromSub($paged, 'page')->toSql()
        );
        $this->assertFalse($paged->useWritePdo);

        $callbackRuns = 0;
        $beforeChild = $connection->table('posts')->select('id')->beforeQuery(function (QueryBuilder $query) use (&$callbackRuns, $nestedFilter): void {
            ++$callbackRuns;
            $nestedFilter($query);
        });
        $this->assertStringContainsString(
            "to_tsvector('polish', \"body\")",
            $connection->table('users')->useWritePdo()->whereExists($beforeChild)->toSql()
        );
        $this->assertFalse($beforeChild->useWritePdo);
        $this->assertSame(1, $callbackRuns);
        $beforeChild->applyBeforeQueryCallbacks();
        $this->assertSame(1, $callbackRuns);

        $lockingChild = $connection->table('orders')->beforeQuery(fn (QueryBuilder $query) => $query->lockForUpdate());
        $connection->table('orders_archive')->useWritePdo()->whereExists($lockingChild);
        $this->assertTrue($lockingChild->useWritePdo);
        $this->assertSame([], $lockingChild->get()->all());

        $writeQuery = $connection->table('articles')->whereFullText('body', 'term', ['language' => 'polish']);
        $this->assertStringContainsString("to_tsvector('polish', \"body\")", $connection->getQueryGrammar()->compileUpdate($writeQuery, ['body' => 'updated']));
        $this->assertStringContainsString("to_tsvector('polish', \"body\")", $connection->getQueryGrammar()->compileUpdateFrom($writeQuery, ['body' => 'updated']));
        $this->assertStringContainsString("to_tsvector('polish', \"body\")", $connection->getQueryGrammar()->compileDelete($writeQuery));

        $this->assertSame(1, $connection->table('archive')->insertUsing(
            ['id'],
            fn (QueryBuilder $sub) => $sub->select('id')->from('articles')->whereFullText('body', 'term', ['language' => 'polish'])
        ));
        $this->assertSame(1, $connection->table('posts')->update([
            'title' => $connection->table('articles')->select('body')->whereFullText('body', 'term', ['language' => 'polish'])->limit(1),
        ]));

        $previousResolver = Model::getConnectionResolver();
        $resolver = Double::for(ConnectionResolverInterface::class)->strict();
        $resolver->allows('connection')->returns($connection);
        Model::setConnectionResolver($resolver);

        try {
            $this->assertStringContainsString(
                "to_tsvector('polish', \"body\")",
                DatabasePostgresConnectionPostStub::query()->useWritePdo()->where($nestedFilter)->toSql()
            );
            $this->assertStringContainsString(
                "to_tsvector('polish', \"body\")",
                DatabasePostgresConnectionPostStub::query()->useWritePdo()->whereHas('articles', $nestedFilter)->toSql()
            );
            $this->assertStringContainsString(
                "to_tsvector('polish', \"body\")",
                DatabasePostgresConnectionPostStub::query()->useWritePdo()
                    ->withExists(['articles' => fn ($query) => $query->whereFullText('body', 'term', ['language' => 'polish'])])
                    ->toSql()
            );

            $scoped = DatabasePostgresConnectionPostStub::query()->select('id')->withGlobalScope('visibility', $nestedFilter);
            $this->assertStringContainsString(
                "to_tsvector('polish', \"body\")",
                $connection->table('users')->useWritePdo()->fromSub($scoped, 'visible_posts')->toSql()
            );
            $this->assertFalse($scoped->getQuery()->useWritePdo);
        } finally {
            $previousResolver !== null
                ? Model::setConnectionResolver($previousResolver)
                : Model::unsetConnectionResolver();
        }
    }

    /**
     * Create a read PDO reporting the given server version.
     */
    protected function commitIdReadPdo(string $version): PDO
    {
        $pdo = Double::for(PDO::class)->strict();
        $pdo->allows('getAttribute')->with(PDO::ATTR_SERVER_VERSION)->returns($version);
        $pdo->allows('quote')->resolves(fn (string $value): string => "'{$value}'");

        return $pdo;
    }

    /**
     * Create a statement returning the given single-column result.
     */
    protected function commitIdStatement(bool|string $value): PDOStatement
    {
        $statement = Double::for(PDOStatement::class)->strict();
        $statement->allows('setFetchMode')->returns(true);
        $statement->allows('bindValue')->returns(true);
        $statement->expects('execute')->returns(true);
        $statement->expects('fetchAll')->returns([(object) ['result' => $value]]);

        return $statement;
    }

    /**
     * Create a read / write connection whose write side fails the test when used.
     */
    protected function newCommitIdConnection(PDO $readPdo): PostgresConnection
    {
        $connection = new PostgresConnection(
            fn () => $this->fail('The write connection was used.'),
            'test_db',
            '',
            ['name' => 'test', 'driver' => 'pgsql'],
        );

        return $connection->setReadPdo($readPdo);
    }

    /**
     * Create a connection with the configured prepare mode.
     */
    protected function newConnection(bool|int $emulatePrepares): PostgresConnection
    {
        return new PostgresConnection(
            new DatabasePostgresConnectionPdoStub,
            'test_db',
            '',
            [
                'name' => 'test',
                'driver' => 'pgsql',
                'options' => [
                    PDO::ATTR_EMULATE_PREPARES => $emulatePrepares,
                ],
            ],
        );
    }
}

class DatabasePostgresConnectionPdoStub extends PDO
{
    public function __construct()
    {
    }
}

class DatabasePostgresConnectionPostStub extends Model
{
    protected ?string $table = 'posts';

    /**
     * @return HasMany<DatabasePostgresConnectionArticleStub, $this>
     */
    public function articles(): HasMany
    {
        return $this->hasMany(DatabasePostgresConnectionArticleStub::class, 'post_id');
    }
}

class DatabasePostgresConnectionArticleStub extends Model
{
    protected ?string $table = 'articles';
}
