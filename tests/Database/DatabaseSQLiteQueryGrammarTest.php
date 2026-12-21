<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Hypervel\Database\Connection;
use Hypervel\Database\PdoConnection;
use Hypervel\Database\Query\Grammars\SQLiteGrammar;
use Hypervel\Database\SQLiteConnection;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonException;
use PDO;

use function array_column;

class DatabaseSQLiteQueryGrammarTest extends TestCase
{
    use VerifiesDoubles;

    public function testUpdateBindingsRejectUnencodableArrays(): void
    {
        $this->expectException(JsonException::class);

        (new SQLiteGrammar(Double::for(Connection::class)->strict()))
            ->prepareBindingsForUpdate([], ['payload' => [NAN]]);
    }

    public function testLimitedAndJoinedWritesUseTheDeclaredKey(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $query = $connection->table('entries')->identifiedBy('token')->limit(2);
        $grammar = $connection->getQueryGrammar();

        $this->assertSame('delete from "entries" where "token" in (select "entries"."token" from "entries" limit 2)', $grammar->compileDelete($query));

        $query->from('entries', 'e')->identifiedBy('e.token')->join('owners', 'owners.id', '=', 'e.owner_id');

        $this->assertSame('update "entries" as "e" set "used" = ? where "e"."token" in (select "e"."token" from "entries" as "e" inner join "owners" on "owners"."id" = "e"."owner_id" limit 2)', $grammar->compileUpdate($query, ['used' => true]));
    }

    public function testTruncationChecksForSequencesInTheTargetSchema(): void
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $connection->statement('create temporary table staging (id integer primary key autoincrement)');
        $connection->table('staging')->insert(['id' => 5]);
        $connection->table('staging')->truncate();
        $this->assertSame(1, $connection->table('staging')->insertGetId(['id' => null]));
        $connection->statement('drop table staging');

        $connection->statement('create table records (id integer primary key autoincrement)');
        $connection->statement("attach database ':memory:' as archive");
        $connection->statement('create table archive.records (id text primary key)');
        $connection->table('records')->insert(['id' => 5]);
        $connection->table('archive.records')->insert(['id' => 'abc']);

        $connection->table('archive.records')->truncate();

        $this->assertSame(0, $connection->table('archive.records')->count());

        $preview = $connection->pretend(fn () => $connection->table('records')->truncate());
        $this->assertContains("delete from \"main\".sqlite_sequence where name = 'records' collate nocase", array_column($preview, 'query'));
        $this->assertSame(1, $connection->table('records')->count());
        $this->assertSame(6, $connection->table('records')->insertGetId(['id' => null]));

        $connection->table('records')->truncate();
        $this->assertSame(1, $connection->table('records')->insertGetId(['id' => null]));
    }

    public function testToRawSql(): void
    {
        $connection = new PdoConnection(new PDO('sqlite::memory:'));
        $grammar = new SQLiteGrammar($connection);

        $query = $grammar->substituteBindingsIntoRawSql(
            'select * from "users" where \'Hello\'\'World?\' IS NOT NULL AND "email" = ?',
            ['foo'],
        );

        $this->assertSame('select * from "users" where \'Hello\'\'World?\' IS NOT NULL AND "email" = \'foo\'', $query);
    }
}
