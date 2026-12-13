<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class InterfaceMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected array $files = [
        'app/Gateway.php',
        'app/Contracts/Gateway.php',
        'app/Interfaces/Gateway.php',
    ];

    public function testItCanGenerateInterfaceFile(): void
    {
        $this->artisan('make:interface', ['name' => 'Gateway'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App;',
            'interface Gateway',
        ], 'app/Gateway.php');
    }

    public function testItCanGenerateInterfaceFileWhenContractsFolderExists(): void
    {
        $interfacesFolderPath = app_path('Contracts');

        /** @var Filesystem $files */
        $files = $this->app->make('files');

        $files->ensureDirectoryExists($interfacesFolderPath);

        $this->artisan('make:interface', ['name' => 'Gateway'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Contracts;',
            'interface Gateway',
        ], 'app/Contracts/Gateway.php');

        $files->deleteDirectory($interfacesFolderPath);
    }

    public function testItCanGenerateInterfaceFileWhenInterfacesFolderExists(): void
    {
        $interfacesFolderPath = app_path('Interfaces');

        /** @var Filesystem $files */
        $files = $this->app->make('files');

        $files->ensureDirectoryExists($interfacesFolderPath);

        $this->artisan('make:interface', ['name' => 'Gateway'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Interfaces;',
            'interface Gateway',
        ], 'app/Interfaces/Gateway.php');

        $files->deleteDirectory($interfacesFolderPath);
    }

    public function testItCanGenerateInterfaceFileForAModule(): void
    {
        $module = $this->createTemporaryModule();
        (new Filesystem)->ensureDirectoryExists($module->sourcePath('Contracts'));

        $this->artisan('make:interface', ['name' => 'PaymentGateway', '--module' => $module->name])
            ->assertExitCode(0);

        $path = $module->sourcePath('Contracts/PaymentGateway.php');
        $this->assertFileExists($path);
        $this->assertStringContainsString('namespace Modules\Shop\Contracts;', file_get_contents($path));
    }
}
