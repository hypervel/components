<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ActivityLog\Database;

use Hypervel\Database\DatabaseManager;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Database\Schema\Builder as SchemaBuilder;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Integration\ActivityLog\Fixtures\InteractsWithActivityLogDatabases;

use function dirname;
use function ksort;

#[RequiresDatabase(['mysql', 'mariadb', 'pgsql'])]
class ActivityLogMigrationDatabaseTest extends TestCase
{
    use InteractsWithActivityLogDatabases;

    public function testMigrationUsesPortableProductionDatabaseTypesAndIndexes(): void
    {
        $connection = $this->app->make(DatabaseManager::class)->connection();
        $driver = $connection->getDriverName();
        [$jsonType, $morphType] = match ($driver) {
            'mysql' => ['json', 'bigint'],
            'mariadb' => ['longtext', 'bigint'],
            'pgsql' => ['jsonb', 'int8'],
        };

        $this->assertActivityLogDatabaseEngine($connection, $driver);
        $schema = $connection->getSchemaBuilder();
        $schema->dropIfExists('activity_log');
        SchemaBuilder::defaultMorphKeyType('int');

        try {
            $this->migration()->up();

            $columns = [];

            foreach ($schema->getColumns('activity_log') as $column) {
                $columns[$column['name']] = $column;
            }

            $this->assertSame($morphType, $columns['subject_id']['type_name']);
            $this->assertSame($morphType, $columns['causer_id']['type_name']);
            $this->assertTrue($columns['subject_id']['nullable']);
            $this->assertTrue($columns['causer_id']['nullable']);
            $this->assertSame($jsonType, $columns['attribute_changes']['type_name']);
            $this->assertSame($jsonType, $columns['properties']['type_name']);

            $indexes = [];

            foreach ($schema->getIndexes('activity_log') as $index) {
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

            $this->migration()->down();
            $this->assertFalse($schema->hasTable('activity_log'));
        } finally {
            $schema->dropIfExists('activity_log');
            SchemaBuilder::defaultMorphKeyType('int');
        }
    }

    /**
     * Load the publish-only activity log migration.
     */
    protected function migration(): Migration
    {
        return require dirname(__DIR__, 4)
            . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php';
    }
}
