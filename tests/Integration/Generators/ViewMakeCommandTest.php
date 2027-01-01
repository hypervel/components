<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class ViewMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected $files = [
        'resources/views/foo.blade.php',
        'tests/Feature/View/FooTest.php',
    ];

    public function testItCanGenerateViewFile(): void
    {
        $this->artisan('make:view', ['name' => 'foo'])
            ->assertExitCode(0);

        $this->assertFilenameExists('resources/views/foo.blade.php');
        $this->assertFilenameNotExists('tests/Feature/View/FooTest.php');
    }

    public function testItCanGenerateViewFileWithTest(): void
    {
        $this->artisan('make:view', ['name' => 'foo', '--test' => true])
            ->assertExitCode(0);

        $this->assertFilenameExists('resources/views/foo.blade.php');
        $this->assertFilenameExists('tests/Feature/View/FooTest.php');
    }

    public function testExistingTestPreventsViewCreation(): void
    {
        $this->artisan('make:test', ['name' => 'View/FooTest'])->assertSuccessful();

        $this->artisan('make:view', ['name' => 'foo', '--test' => true])->assertExitCode(1);
        $this->assertFilenameNotExists('resources/views/foo.blade.php');
    }

    public function testItCanGenerateViewAndTestForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:view', [
            'name' => 'orders.show',
            '--test' => true,
            '--module' => $module->name,
        ])->assertExitCode(0);

        $this->assertFileExists($module->path('resources/views/orders/show.blade.php'));

        $testPath = $module->path('tests/Feature/View/Orders/ShowTest.php');
        $this->assertFileExists($testPath);
        $contents = file_get_contents($testPath);
        $this->assertStringContainsString('namespace Modules\Shop\Tests\Feature\View\Orders;', $contents);
        $this->assertStringContainsString("'shop::orders.show'", $contents);
    }
}
