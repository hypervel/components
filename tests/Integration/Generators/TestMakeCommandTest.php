<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class TestMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected $files = [
        'tests/Feature/FooTest.php',
        'tests/Unit/FooTest.php',
    ];

    public function testItCanGenerateFeatureTest(): void
    {
        $this->artisan('make:test', ['name' => 'FooTest'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace Tests\Feature;',
            'use Hypervel\Foundation\Testing\RefreshDatabase;',
            'use Hypervel\Foundation\Testing\WithFaker;',
            'use Tests\TestCase;',
            'class FooTest extends TestCase',
        ], 'tests/Feature/FooTest.php');
    }

    public function testItCanGenerateUnitTest(): void
    {
        $this->artisan('make:test', ['name' => 'FooTest', '--unit' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace Tests\Unit;',
            'use Hypervel\Foundation\Testing\Attributes\UnitTest;',
            'use Tests\TestCase;',
            'class FooTest extends TestCase',
            '#[UnitTest]',
        ], 'tests/Unit/FooTest.php');
    }

    public function testItCanGenerateFeatureAndUnitTestsForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:test', ['name' => 'OrderTest', '--module' => $module->name])
            ->assertExitCode(0);

        $featurePath = $module->path('tests/Feature/OrderTest.php');
        $this->assertFileExists($featurePath);
        $this->assertStringContainsString('namespace Modules\Shop\Tests\Feature;', file_get_contents($featurePath));

        $this->artisan('make:test', ['name' => 'PriceCalculatorTest', '--unit' => true, '--module' => $module->name])
            ->assertExitCode(0);

        $unitPath = $module->path('tests/Unit/PriceCalculatorTest.php');
        $this->assertFileExists($unitPath);
        $this->assertStringContainsString('namespace Modules\Shop\Tests\Unit;', file_get_contents($unitPath));
    }
}
