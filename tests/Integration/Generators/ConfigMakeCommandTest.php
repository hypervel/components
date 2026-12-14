<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class ConfigMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    public function testItCanGenerateConfigFileForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:config', [
            'name' => 'shop',
            '--module' => $module->name,
        ])->assertExitCode(0);

        $path = $module->path('config/shop.php');
        $this->assertFileExists($path);
        $this->assertStringContainsString('return [', file_get_contents($path));
    }
}
