<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Queue\Console\TableCommand;

class QueueTableCommandTest extends TestCase
{
    public function testCreateMakesMigration(): void
    {
        $this->artisan(TableCommand::class)->assertExitCode(0);

        $this->assertMigrationFileContains([
            'use Hypervel\Database\Migrations\Migration;',
            'return new class extends Migration',
            'Schema::create(\'jobs\', function (Blueprint $table) {',
            'Schema::dropIfExists(\'jobs\');',
        ], 'create_jobs_table.php');
    }

    public function testJobsMigrationDoesNotPreventCreatingBatchAndFailedJobTables(): void
    {
        $this->app->make('files')->put(database_path('migrations/0001_01_01_000002_create_jobs_table.php'), '<?php');

        $this->artisan('make:queue-table')->expectsOutputToContain('Migration already exists.')->assertFailed();
        $this->artisan('make:queue-batches-table')->assertSuccessful();
        $this->artisan('make:queue-failed-table')->assertSuccessful();

        $this->assertMigrationFileExists('create_job_batches_table.php');
        $this->assertMigrationFileExists('create_failed_jobs_table.php');
    }
}
