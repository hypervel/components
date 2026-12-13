<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class TraitMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected array $files = [
        'app/FooTrait.php',
        'app/Traits/FooTrait.php',
        'app/Concerns/FooTrait.php',
    ];

    public function testItCanGenerateTraitFile(): void
    {
        $this->artisan('make:trait', ['name' => 'FooTrait'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App;',
            'trait FooTrait',
        ], 'app/FooTrait.php');
    }

    public function testItCanGenerateTraitFileWhenTraitsFolderExists(): void
    {
        $traitsFolderPath = app_path('Traits');

        /** @var Filesystem $files */
        $files = $this->app->make('files');

        $files->ensureDirectoryExists($traitsFolderPath);

        $this->artisan('make:trait', ['name' => 'FooTrait'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Traits;',
            'trait FooTrait',
        ], 'app/Traits/FooTrait.php');

        $files->deleteDirectory($traitsFolderPath);
    }

    public function testItCanGenerateTraitFileWhenConcernsFolderExists(): void
    {
        $traitsFolderPath = app_path('Concerns');

        /** @var Filesystem $files */
        $files = $this->app->make('files');

        $files->ensureDirectoryExists($traitsFolderPath);

        $this->artisan('make:trait', ['name' => 'FooTrait'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Concerns;',
            'trait FooTrait',
        ], 'app/Concerns/FooTrait.php');

        $files->deleteDirectory($traitsFolderPath);
    }

    public function testItCanGenerateTraitFileForAModule(): void
    {
        $module = $this->createTemporaryModule();
        (new Filesystem)->ensureDirectoryExists($module->sourcePath('Concerns'));

        $this->artisan('make:trait', ['name' => 'HasOrders', '--module' => $module->name])
            ->assertExitCode(0);

        $path = $module->sourcePath('Concerns/HasOrders.php');
        $this->assertFileExists($path);
        $this->assertStringContainsString('namespace Modules\Shop\Concerns;', file_get_contents($path));
    }
}
