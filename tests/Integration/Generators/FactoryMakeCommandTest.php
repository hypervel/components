<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class FactoryMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected array $files = [
        'database/factories/FooFactory.php',
        'database/factories/PlantFactory.php',
        'database/factories/Carbon/CarbonFactory.php',
        'app/Models/Factory.php',
        'app/Models/Café.php',
        'app/Billing/ReceiptFactory.php',
    ];

    public function testItCanGenerateFactoryFile(): void
    {
        $this->artisan('make:factory', ['name' => 'FooFactory'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace Database\Factories;',
            'use Hypervel\Database\Eloquent\Factories\Factory;',
            '@extends Factory<\App\Models\Foo>',
            'protected ?string $model = \App\Models\Foo::class;',
            'class FooFactory extends Factory',
            'public function definition()',
        ], 'database/factories/FooFactory.php');
    }

    public function testRelativeFactoryNameUsesTheLocalModelEvenWhenTheDependencyClassExists(): void
    {
        $this->artisan('make:factory', ['name' => 'Carbon/Carbon'])->assertSuccessful();

        $this->assertFileContains([
            'protected ?string $model = \App\Models\Carbon\Carbon::class;',
        ], 'database/factories/Carbon/CarbonFactory.php');
    }

    public function testFactoryOutsideTheDefaultDirectoryUsesTheModelRelativeToTheAppNamespace(): void
    {
        $this->artisan('make:factory', ['name' => 'App/Billing/ReceiptFactory'])->assertSuccessful();

        $this->assertFileContains([
            'protected ?string $model = \App\Models\Billing\Receipt::class;',
        ], 'app/Billing/ReceiptFactory.php');
    }

    public function testItCanGenerateFactoryFileForModelsNamedLikeFactoryClasses(): void
    {
        $this->artisan('make:model', ['name' => 'Factory'])->assertSuccessful();
        $this->artisan('make:factory', ['name' => 'PlantFactory', '--model' => 'Factory'])
            ->assertExitCode(0);

        $this->assertFileContains([
            '@extends Factory<\App\Models\Factory>',
            'class PlantFactory extends Factory',
        ], 'database/factories/PlantFactory.php');
        $this->assertFileNotContains([
            'use App\Models\Factory;',
        ], 'database/factories/PlantFactory.php');
        $this->assertPhpFileCompiles('database/factories/PlantFactory.php');
    }

    public function testItAcceptsAModelNameOutsideAscii(): void
    {
        $this->artisan('make:model', ['name' => 'Café'])->assertSuccessful();
        $this->artisan('make:factory', ['name' => 'FooFactory', '--model' => 'App\Models\Café'])
            ->assertExitCode(0);

        $this->assertFileContains([
            '@extends Factory<\App\Models\Café>',
        ], 'database/factories/FooFactory.php');
    }

    public function testABlankModelIsRejectedInsteadOfGuessingOne(): void
    {
        $this->artisan('make:factory', ['name' => 'FooFactory', '--model' => ''])
            ->assertOutputContains('The --model option requires a value.')
            ->assertExitCode(1);

        $this->assertFilenameNotExists('database/factories/FooFactory.php');
    }

    public function testItCanGenerateFactoryFileForAModule(): void
    {
        $module = $this->createTemporaryModule();
        (new Filesystem)->ensureDirectoryExists($module->sourcePath('Models'));
        $this->artisan('make:model', ['name' => 'Order', '--module' => $module->name])->assertSuccessful();

        $this->artisan('make:factory', [
            'name' => 'OrderFactory',
            '--model' => 'Order',
            '--module' => $module->name,
        ])->assertExitCode(0);

        $path = $module->path('database/factories/OrderFactory.php');
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertStringContainsString('namespace Modules\Shop\Database\Factories;', $contents);
        $this->assertStringContainsString('@extends Factory<\Modules\Shop\Models\Order>', $contents);
    }
}
