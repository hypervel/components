<?php

declare(strict_types=1);

namespace Hypervel\Tests\ActivityLog\Database;

use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function dirname;
use function ksort;

#[RequiresDatabase('sqlite')]
class ActivityLogMigrationTest extends TestCase
{
    public function tearDown(): void
    {
        Schema::dropIfExists('activity_log');
        SchemaBuilder::defaultMorphKeyType('int');

        parent::tearDown();
    }

    public function testMigrationCreatesExpectedColumnsAndIndexes(): void
    {
        $this->migration()->up();

        $this->assertSame([
            'id',
            'log_name',
            'description',
            'subject_type',
            'subject_id',
            'event',
            'causer_type',
            'causer_id',
            'attribute_changes',
            'properties',
            'created_at',
            'updated_at',
        ], Schema::getColumnListing('activity_log'));

        $columns = [];

        foreach (Schema::getColumns('activity_log') as $column) {
            $columns[$column['name']] = $column;
        }

        $this->assertSame('integer', $columns['id']['type_name']);
        $this->assertFalse($columns['description']['nullable']);
        $this->assertTrue($columns['log_name']['nullable']);
        $this->assertTrue($columns['subject_type']['nullable']);
        $this->assertTrue($columns['subject_id']['nullable']);
        $this->assertTrue($columns['event']['nullable']);
        $this->assertTrue($columns['causer_type']['nullable']);
        $this->assertTrue($columns['causer_id']['nullable']);
        $this->assertSame('text', $columns['attribute_changes']['type_name']);
        $this->assertSame('text', $columns['properties']['type_name']);

        $indexes = [];

        foreach (Schema::getIndexes('activity_log') as $index) {
            if (! $index['primary']) {
                $indexes[$index['name']] = $index['columns'];
            }
        }

        ksort($indexes);

        $this->assertSame([
            'activity_log_causer' => ['causer_type', 'causer_id'],
            'activity_log_created_at_id_index' => ['created_at', 'id'],
            'activity_log_name_created_at_id_index' => ['log_name', 'created_at', 'id'],
            'activity_log_subject' => ['subject_type', 'subject_id'],
        ], $indexes);
    }

    #[DataProvider('morphKeyTypes')]
    public function testMigrationUsesConfiguredMorphKeyType(string $morphKeyType, string $columnType): void
    {
        SchemaBuilder::defaultMorphKeyType($morphKeyType);

        $this->migration()->up();

        $this->assertSame($columnType, Schema::getColumnType('activity_log', 'subject_id'));
        $this->assertSame($columnType, Schema::getColumnType('activity_log', 'causer_id'));
    }

    /**
     * Provide supported morph key types and their SQLite column types.
     *
     * @return array<string, array{string, string}>
     */
    public static function morphKeyTypes(): array
    {
        return [
            'integer' => ['int', 'integer'],
            'UUID' => ['uuid', 'varchar'],
            'ULID' => ['ulid', 'varchar'],
        ];
    }

    public function testMigrationCanBeReversed(): void
    {
        $migration = $this->migration();

        $migration->up();

        $this->assertTrue(Schema::hasTable('activity_log'));

        $migration->down();

        $this->assertFalse(Schema::hasTable('activity_log'));
    }

    /**
     * Load the publish-only activity log migration.
     */
    protected function migration(): Migration
    {
        return require dirname(__DIR__, 3)
            . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php';
    }
}
