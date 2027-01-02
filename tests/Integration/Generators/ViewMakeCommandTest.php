<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

use function file_put_contents;

class ViewMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected $files = [
        'resources/views/foo.blade.php',
        'resources/views/foo-bar.blade.php',
        'resources/views/foo_bar.blade.php',
        'tests/Feature/View/FooBarTest.php',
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

    public function testAnExistingTestIsKeptUnlessForced(): void
    {
        $this->artisan('make:view', ['name' => 'foo-bar', '--test' => true])->assertExitCode(0);

        $test = base_path('tests/Feature/View/FooBarTest.php');
        file_put_contents($test, '<?php // edited');

        // A different view that maps to the same test class.
        $this->artisan('make:view', ['name' => 'foo_bar', '--test' => true])
            ->assertOutputContains('already exists.')
            ->assertFailed();

        $this->assertFilenameNotExists('resources/views/foo_bar.blade.php');

        $this->assertSame('<?php // edited', file_get_contents($test));

        $this->artisan('make:view', ['name' => 'foo_bar', '--test' => true, '--force' => true])->assertExitCode(0);

        $this->assertFilenameExists('resources/views/foo_bar.blade.php');
        $this->assertStringContainsString('class FooBarTest', file_get_contents($test));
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
