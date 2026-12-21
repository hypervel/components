<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Session\Console\SessionTableCommand;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

use function glob;

class SessionTableCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    public function testCreateMakesMigration(): void
    {
        $this->artisan(SessionTableCommand::class)->assertExitCode(0);

        $this->assertMigrationFileContains([
            'use Hypervel\Database\Migrations\Migration;',
            'return new class extends Migration',
            "Schema::create('sessions', function (Blueprint \$table) {",
            "\$table->string('user_id')->nullable();",
            "\$table->string('auth_provider')->nullable();",
            "\$table->ipAddress('ip_address')->nullable();",
            "\$table->index('user_id')->whereNotNull('user_id');",
            "Schema::dropIfExists('sessions');",
        ], 'create_sessions_table.php');
    }

    public function testCreateMakesMigrationInTheSelectedModule(): void
    {
        $module = $this->createTemporaryModule('shop');

        $this->artisan(SessionTableCommand::class, ['--module' => 'shop'])->assertExitCode(0);

        $this->assertCount(1, glob($module->path('database/migrations/*_create_sessions_table.php')));
        $this->assertMigrationFileDoesNotExists('create_sessions_table.php');

        $this->artisan(SessionTableCommand::class, ['--module' => 'shop'])
            ->expectsOutputToContain('Migration already exists.')
            ->assertExitCode(1);
    }
}
