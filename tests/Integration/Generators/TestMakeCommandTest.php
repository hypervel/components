<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

class TestMakeCommandTest extends TestCase
{
    protected $files = [
        'tests/Feature/FooTest.php',
        'tests/Unit/FooTest.php',
        'tests/Checks/Tests/SmokeTest.php',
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

    public function testItGeneratesCustomNamespacesUnderTheTestsDirectory(): void
    {
        $this->artisan('make:test', ['name' => 'SmokeTest', '--target-namespace' => 'Checks\Tests'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace Checks\Tests;',
            'class SmokeTest extends TestCase',
        ], 'tests/Checks/Tests/SmokeTest.php');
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
}
