<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

use function dirname;
use function file_put_contents;

class ControllerMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected array $files = [
        'stubs/test.stub',
        'app/Http/Controllers/Controller.php',
        'app/Http/Controllers/ShowPostController.php',
        'tests/Feature/Http/Controllers/ShowPostControllerTest.php',
    ];

    public function testGeneratesAStandaloneControllerWhenABaseControllerExists(): void
    {
        $files = new Filesystem;
        $files->ensureDirectoryExists($this->app->path('Http/Controllers'));
        $files->put($this->app->path('Http/Controllers/Controller.php'), '<?php namespace App\Http\Controllers; abstract class Controller {}');

        $this->artisan('make:controller', ['name' => 'ShowPostController'])->assertSuccessful();

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use Hypervel\Http\Request;',
            'use Symfony\Component\HttpFoundation\Response;',
            'final class ShowPostController',
            'public function __invoke(Request $request): Response',
            'return new Response(status: 501);',
        ], 'app/Http/Controllers/ShowPostController.php');
        $this->assertFileNotContains(['extends Controller'], 'app/Http/Controllers/ShowPostController.php');
        $this->assertFilenameNotExists('tests/Feature/Http/Controllers/ShowPostControllerTest.php');
    }

    public function testItCanGenerateControllerFileWithTest(): void
    {
        $this->artisan('make:controller', ['name' => 'ShowPostController', '--test' => true])->assertSuccessful();

        $this->assertFilenameExists('app/Http/Controllers/ShowPostController.php');
        $this->assertFilenameExists('tests/Feature/Http/Controllers/ShowPostControllerTest.php');
    }

    public function testInvalidTestStubPreventsBothWrites(): void
    {
        $stub = base_path('stubs/test.stub');
        (new Filesystem)->ensureDirectoryExists(dirname($stub));
        file_put_contents($stub, '<?php class {');

        $this->artisan('make:controller', ['name' => 'ShowPostController', '--test' => true])
            ->assertOutputContains('is not valid PHP')
            ->assertFailed();

        $this->assertFilenameNotExists('app/Http/Controllers/ShowPostController.php');
        $this->assertFilenameNotExists('tests/Feature/Http/Controllers/ShowPostControllerTest.php');
    }

    public function testGeneratesControllerAndTestForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:controller', [
            'name' => 'ShowOrderController',
            '--module' => $module->name,
            '--test' => true,
        ])->assertSuccessful();

        $controller = file_get_contents($module->sourcePath('Http/Controllers/ShowOrderController.php'));
        $this->assertStringContainsString('namespace Modules\Shop\Http\Controllers;', $controller);
        $this->assertFileExists($module->path('tests/Feature/Http/Controllers/ShowOrderControllerTest.php'));
    }
}
