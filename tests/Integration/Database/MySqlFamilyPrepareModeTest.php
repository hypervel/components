<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\BinaryParameter;
use Hypervel\Database\QueryException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;

use function random_bytes;

#[RequiresDatabase(['mysql', 'mariadb'])]
#[RequiresPhpExtension('pdo_mysql')]
class MySqlFamilyPrepareModeTest extends DatabaseTestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $connection = $config->array('database.connections.' . $config->string('database.default'));

        // Neither the setting nor the PDO option is given, so the connector's own default applies.
        $default = $connection;
        unset($default['emulate_prepares'], $default['options'][PDO::ATTR_EMULATE_PREPARES]);

        $config->set('database.connections.emulated', $default);
        $config->set('database.connections.native', ['emulate_prepares' => false] + $default);
        $config->set('database.connections.batches', [
            'options' => [Mysql::ATTR_MULTI_STATEMENTS => true] + ($connection['options'] ?? []),
        ] + $connection);
    }

    protected function afterRefreshingDatabase(): void
    {
        Schema::create('prepare_mode_values', function (Blueprint $table): void {
            $table->id();
            $table->text('text_value');
            $table->binary('binary_value');
        });

        DB::unprepared('drop procedure if exists prepare_mode_result_sets');
        DB::unprepared('create procedure prepare_mode_result_sets() begin select 1 as first_number; select 2 as second_number; end');
    }

    protected function destroyDatabaseMigrations(): void
    {
        DB::unprepared('drop procedure if exists prepare_mode_result_sets');
        Schema::drop('prepare_mode_values');
    }

    public function testPreparesAreEmulatedUnlessTheConnectionAsksForNativeOnes(): void
    {
        $this->assertTrue((bool) DB::connection('emulated')->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES));
        $this->assertFalse((bool) DB::connection('native')->getPdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES));
    }

    #[TestWith(['emulated'])]
    #[TestWith(['native'])]
    public function testSeveralStatementsInOneQueryAreRejected(string $connection): void
    {
        try {
            DB::connection($connection)->select('select ? as first_number; select 2 as second_number', [1]);
            $this->fail('A prepared query carrying two statements should be rejected.');
        } catch (QueryException) {
        }

        $this->expectException(QueryException::class);

        DB::connection($connection)->unprepared('set @first_number = 1; set @second_number = 2');
    }

    public function testSeveralUnpreparedStatementsRunWhenTheConnectionEnablesThem(): void
    {
        $connection = DB::connection('batches');

        $this->assertTrue($connection->unprepared('set @first_number = 1; set @second_number = 2'));
        $this->assertEquals(3, $connection->scalar('select @first_number + @second_number'));
    }

    #[TestWith(['emulated'])]
    #[TestWith(['native'])]
    public function testProceduresStillReturnSeveralResultSets(string $connection): void
    {
        // The call itself reports its status as a last, empty result.
        $this->assertEquals(
            [[(object) ['first_number' => 1]], [(object) ['second_number' => 2]], []],
            DB::connection($connection)->selectResultSets('call prepare_mode_result_sets()'),
        );
    }

    #[TestWith(['emulated'])]
    #[TestWith(['native'])]
    public function testBoundTextAndBinaryValuesAreStoredUnchanged(string $connection): void
    {
        $text = "日本語 😀 it's \"quoted\" \\ back\\slash % _ \u{00bf}";
        $binary = "\x00\x27\x5c\xbf\x27\xff\x1a\x0a\x0d\"" . random_bytes(32);

        DB::connection($connection)->table('prepare_mode_values')->insert([
            'text_value' => $text,
            'binary_value' => new BinaryParameter($binary),
        ]);

        $row = DB::connection($connection)->table('prepare_mode_values')->where('text_value', $text)->sole();

        $this->assertSame($text, $row->text_value);
        $this->assertSame($binary, $row->binary_value);
    }
}
