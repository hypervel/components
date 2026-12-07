<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\Postgres;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use PDO;

class PostgresPrepareModeTest extends PostgresTestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $connection = $config->array('database.connections.pgsql');

        // Neither the setting nor the PDO option is given, so the connector's own default applies.
        $default = $connection;
        unset($default['emulate_prepares'], $default['options'][PDO::ATTR_EMULATE_PREPARES]);

        $config->set('database.connections.default_mode', $default);
        $config->set('database.connections.emulated', ['emulate_prepares' => true] + $default);
    }

    protected function afterRefreshingDatabase(): void
    {
        Schema::create('prepare_mode_values', function (Blueprint $table): void {
            $table->id();
            $table->boolean('active');
            $table->string('label');
        });
    }

    protected function destroyDatabaseMigrations(): void
    {
        Schema::dropIfExists('prepare_mode_values');
    }

    public function testDefaultModeCreatesNoServerSidePreparedStatements(): void
    {
        $default = DB::connection('default_mode');

        $this->assertFalse((bool) $default->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES));

        // Named prepares list this query itself (count = 1); PQexecParams leaves 0 prepared statements.
        $this->assertSame(0, (int) $default->scalar('select count(*) from pg_prepared_statements where 1 = ?', [1]));
    }

    public function testDefaultInfersParameterTypesForBooleanAndTextColumns(): void
    {
        $connection = DB::connection('default_mode');

        $connection->table('prepare_mode_values')->insert([
            ['active' => 1, 'label' => 101],
            ['active' => 0, 'label' => 202],
            ['active' => true, 'label' => 'real'],
        ]);

        $this->assertSame(2, $connection->table('prepare_mode_values')->where('active', 1)->count());
        $this->assertSame(2, $connection->table('prepare_mode_values')->where('active', true)->count());
        $this->assertSame(1, $connection->table('prepare_mode_values')->where('active', 0)->count());
        $this->assertSame(2, $connection->table('prepare_mode_values')->whereIn('active', [1])->count());

        $updated = $connection->table('prepare_mode_values')
            ->where('label', 101)
            ->update(['active' => 0, 'label' => 303]);

        $this->assertSame(1, $updated);
        $this->assertSame(1, $connection->table('prepare_mode_values')->where('label', 303)->where('active', 0)->count());
    }

    public function testSeveralStatementsInOnePreparedQueryAreRejected(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('cannot insert multiple commands into a prepared statement');

        DB::connection('default_mode')->select('select ? as first_number; select 2 as second_number', [1]);
    }

    public function testExplicitEmulatedPreparesBindsBooleans(): void
    {
        $connection = DB::connection('emulated');

        $this->assertTrue((bool) $connection->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES));

        $connection->table('prepare_mode_values')->insert([
            ['active' => true, 'label' => 'enabled'],
            ['active' => false, 'label' => 'disabled'],
        ]);

        $this->assertSame(1, $connection->table('prepare_mode_values')->where('active', true)->count());
        $this->assertSame(1, $connection->table('prepare_mode_values')->where('active', false)->count());
    }
}
