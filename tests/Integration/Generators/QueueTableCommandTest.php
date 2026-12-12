<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Queue\Console\TableCommand;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

use function glob;

class QueueTableCommandTest extends TestCase
{
    use CreatesTemporaryModules;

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

    public function testCreateMakesMigrationInTheSelectedModule(): void
    {
        $module = $this->createTemporaryModule('shop');

        $this->artisan(TableCommand::class, ['--module' => 'shop'])->assertExitCode(0);

        $this->assertCount(1, glob($module->path('database/migrations/*_create_jobs_table.php')));
        $this->assertMigrationFileDoesNotExists('create_jobs_table.php');

        $this->artisan(TableCommand::class, ['--module' => 'shop'])
            ->expectsOutputToContain('Migration already exists.')
            ->assertExitCode(1);
    }
}
