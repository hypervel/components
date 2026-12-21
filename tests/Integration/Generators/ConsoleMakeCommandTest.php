<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class ConsoleMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected $files = [
        'app/Console/Commands/FooCommand.php',
    ];

    public function testItCanGenerateConsoleFile(): void
    {
        $this->artisan('make:command', ['name' => 'FooCommand'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Console\Commands;',
            'use Hypervel\Console\Command;',
            "protected ?string \$signature = 'app:foo-command';",
            "protected string \$description = 'Command description';",
            'class FooCommand extends Command',
        ], 'app/Console/Commands/FooCommand.php');
    }

    public function testItCanGenerateConsoleFileWithCommandOption(): void
    {
        $this->artisan('make:command', ['name' => 'FooCommand', '--command' => 'foo:bar'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Console\Commands;',
            'use Hypervel\Console\Command;',
            "protected ?string \$signature = 'foo:bar';",
            "protected string \$description = 'Command description';",
            'class FooCommand extends Command',
        ], 'app/Console/Commands/FooCommand.php');
    }

    public function testItCanGenerateConsoleFileForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:command', [
            'name' => 'SyncOrders',
            '--module' => $module->name,
        ])->assertExitCode(0);

        $path = $module->sourcePath('Console/Commands/SyncOrders.php');
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertStringContainsString('namespace Modules\Shop\Console\Commands;', $contents);
        $this->assertStringContainsString("protected ?string \$signature = 'shop:sync-orders';", $contents);
    }
}
