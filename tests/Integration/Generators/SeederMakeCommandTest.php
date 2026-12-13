<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class SeederMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected array $files = [
        'database/seeders/FooSeeder.php',
    ];

    public function testItCanGenerateSeederFile(): void
    {
        $this->artisan('make:seeder', ['name' => 'FooSeeder'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace Database\Seeders;',
            'use Hypervel\Database\Seeder;',
            'class FooSeeder extends Seeder',
            'public function run()',
        ], 'database/seeders/FooSeeder.php');
    }

    public function testItCanGenerateSeederFileForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:seeder', [
            'name' => 'OrderSeeder',
            '--module' => $module->name,
        ])->assertExitCode(0);

        $path = $module->path('database/seeders/OrderSeeder.php');
        $this->assertFileExists($path);
        $this->assertStringContainsString('namespace Modules\Shop\Database\Seeders;', file_get_contents($path));
    }
}
