<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\MutationRoutingTest;

use Hypervel\Database\Capsule\Manager;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Prunable;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Database\Concerns\InteractsWithInMemoryConnection;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;

final class MutationRoutingTest extends TestCase
{
    use InteractsWithInMemoryConnection;

    private SQLiteConnection $connection;

    private PDO $reader;

    private PDO $writer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = $this->useInMemoryConnection();
        $this->writer = $this->connection->getPdo();
        $this->reader = new PDO('sqlite::memory:');
        $this->connection->setReadPdo($this->reader);
    }

    public function testPivotChangesUseCurrentMemberships(): void
    {
        foreach ([$this->reader, $this->writer] as $database) {
            $database->exec('create table grants (account_id integer, role_id integer, enabled integer default 0, unique(account_id, role_id))');
        }
        $this->reader->exec('insert into grants values (1, 10, 0)');
        $this->writer->exec('insert into grants values (1, 20, 0), (1, 30, 0)');
        $roles = (new Account)->roles();

        $this->connection->enableQueryLog();
        $this->assertSame([10], $roles->sync([10, 20, 30])['attached']);
        $this->assertCount(2, $this->connection->getQueryLog());
        $this->assertSame([10], $roles->allRelatedIds()->all());
        $this->assertSame([20], $roles->toggle([20], false)['detached']);

        $roles->using(Grant::class);
        $this->assertSame(1, $roles->updateExistingPivot(30, ['enabled' => 1], false));
        $this->assertSame(1, $roles->detach(30, false));
        $this->assertSame([10], $this->writer->query('select role_id from grants')->fetchAll(PDO::FETCH_COLUMN));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testTouchUpdatesOnlyCurrentMembersWithoutPinningTheRelation(bool $through): void
    {
        foreach ([$this->reader, $this->writer] as $database) {
            $database->exec('create table roles (id integer primary key, team_id integer, updated_at datetime)');
            $database->exec('insert into roles values (10, 1, null), (20, 2, null)');
            $database->exec('create table grants (account_id integer, role_id integer)');
            $database->exec('create table teams (id integer primary key, account_id integer)');
        }
        $this->reader->exec('insert into grants values (1, 10); insert into teams values (1, 1)');
        $this->writer->exec('insert into grants values (1, 20); insert into teams values (2, 1)');
        $account = new Account;
        $relation = $through ? $account->hasManyThrough(Role::class, Team::class) : $account->roles();

        $this->connection->enableQueryLog();
        $relation->touch();

        $this->assertCount(2, $this->connection->getQueryLog());
        $this->assertSame([20], $this->writer->query('select id from roles where updated_at is not null')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([10], $relation->allRelatedIds()->all());
    }

    public function testPruneAndDestroySelectTheirTargetsOnTheWriter(): void
    {
        foreach ([$this->reader, $this->writer] as $database) {
            $database->exec('create table invitations (id integer primary key, expired integer, deleted_at datetime)');
        }
        $this->reader->exec('insert into invitations values (1, 1, null)');
        $this->writer->exec('insert into invitations values (1, 0, null), (2, 0, null), (3, 0, null)');

        $this->connection->enableQueryLog();
        $this->assertSame(0, (new Invitation)->pruneAll());
        $this->assertSame(1, Invitation::destroy(2));
        $this->assertSame(1, Invitation::forceDestroy(3));
        $this->assertCount(5, $this->connection->getQueryLog());
        $this->assertSame([1], $this->writer->query('select id from invitations where deleted_at is null')->fetchAll(PDO::FETCH_COLUMN));
    }

    #[TestWith(['sync'])]
    #[TestWith(['emptySync'])]
    #[TestWith(['touch'])]
    #[TestWith(['touchThrough'])]
    public function testReaderAliasIsRejectedBeforeSelectingRelatedIds(string $operation): void
    {
        $this->connection->setReadWriteType('read');
        $account = new Account;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('::read] cannot be used here');
        match ($operation) {
            'sync' => $account->roles()->sync([1]),
            'emptySync' => $account->roles()->syncWithoutDetaching([]),
            'touch' => $account->roles()->touch(),
            'touchThrough' => $account->hasManyThrough(Role::class, Team::class)->touch(),
        };
    }

    #[TestWith(['other', false])]
    #[TestWith(['other::read', false])]
    #[TestWith(['other', true])]
    #[TestWith(['other::read', true])]
    public function testTouchStaysOnTheConnectionThatSelectedTheKeys(string $target, bool $through): void
    {
        $database = new Manager;
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'other');
        $database->bootEloquent();
        $connection = $database->getConnection();
        $original = $connection->getPdo();
        $original->exec('create table grants (account_id integer, role_id integer); insert into grants values (1, 20)');
        $original->exec('create table teams (id integer primary key, account_id integer); insert into teams values (2, 1)');
        $other = $database->getConnection('other')->getPdo();
        foreach ([$original, $other] as $handle) {
            $handle->exec('create table roles (id integer primary key, team_id integer, updated_at datetime); insert into roles values (20, 2, null)');
        }
        $account = new Account;
        $roles = $through ? $account->hasManyThrough(Role::class, Team::class) : $account->roles();

        $connection->enableQueryLog();
        $database->getDatabaseManager()->usingConnection($target, $roles->touch(...));

        $this->assertCount(2, $connection->getQueryLog());
        $this->assertNotNull($original->query('select updated_at from roles where id = 20')->fetchColumn());
        $this->assertNull($other->query('select updated_at from roles where id = 20')->fetchColumn());
    }
}

final class Account extends Model
{
    protected array $attributes = ['id' => 1];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'grants');
    }
}

final class Role extends Model
{
}

final class Team extends Model
{
}

final class Grant extends Pivot
{
}

final class Invitation extends Model
{
    use Prunable;
    use SoftDeletes;

    public bool $timestamps = false;

    public function prunable(): Builder
    {
        return $this->newQuery()->where('expired', 1);
    }
}
