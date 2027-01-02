<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class ScopeMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    public function testItCanGenerateScopeFileForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:scope', ['name' => 'PublishedScope', '--module' => $module->name])
            ->assertExitCode(0);

        $path = $module->sourcePath('Models/Scopes/PublishedScope.php');
        $this->assertFileExists($path);
        $this->assertStringContainsString('namespace Modules\Shop\Models\Scopes;', file_get_contents($path));

        $this->artisan('make:scope', ['name' => 'ActiveScope', '--module' => $module->name])
            ->assertExitCode(0);

        $modelsPath = $module->sourcePath('Models/Scopes/ActiveScope.php');
        $this->assertFileExists($modelsPath);
        $this->assertStringContainsString('namespace Modules\Shop\Models\Scopes;', file_get_contents($modelsPath));
    }
}
