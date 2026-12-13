<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class ScopeMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    public function testItCanGenerateScopeFileForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:scope', ['name' => 'PublishedScope', '--module' => $module->name])
            ->assertExitCode(0);

        $rootPath = $module->sourcePath('Scopes/PublishedScope.php');
        $this->assertFileExists($rootPath);
        $this->assertStringContainsString('namespace Modules\Shop\Scopes;', file_get_contents($rootPath));

        (new Filesystem)->ensureDirectoryExists($module->sourcePath('Models'));

        $this->artisan('make:scope', ['name' => 'ActiveScope', '--module' => $module->name])
            ->assertExitCode(0);

        $modelsPath = $module->sourcePath('Models/Scopes/ActiveScope.php');
        $this->assertFileExists($modelsPath);
        $this->assertStringContainsString('namespace Modules\Shop\Models\Scopes;', file_get_contents($modelsPath));
    }
}
