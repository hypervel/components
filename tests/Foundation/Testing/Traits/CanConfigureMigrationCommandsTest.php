<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Testing\Traits;

use Hypervel\Foundation\Testing\Attributes\Seed;
use Hypervel\Foundation\Testing\Attributes\Seeder;
use Hypervel\Foundation\Testing\Traits\CanConfigureMigrationCommands;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

class CanConfigureMigrationCommandsTest extends TestCase
{
    protected $traitObject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->traitObject = new CanConfigureMigrationCommandsTestMockClass;
    }

    private function __reflectAndSetupAccessibleForProtectedTraitMethod($methodName)
    {
        return new ReflectionMethod(
            $this->traitObject::class,
            $methodName
        );
    }

    public function testMigrateFreshUsingDefault(): void
    {
        $migrateFreshUsingReflection = $this->__reflectAndSetupAccessibleForProtectedTraitMethod('migrateFreshUsing');

        $expected = [
            '--drop-views' => false,
            '--drop-types' => false,
            '--seed' => false,
        ];

        $this->assertEquals($expected, $migrateFreshUsingReflection->invoke($this->traitObject));
    }

    public function testMigrateFreshUsingWithPropertySets(): void
    {
        $migrateFreshUsingReflection = $this->__reflectAndSetupAccessibleForProtectedTraitMethod('migrateFreshUsing');

        $expected = [
            '--drop-views' => true,
            '--drop-types' => false,
            '--seed' => false,
        ];

        $this->traitObject->dropViews = true;

        $this->assertEquals($expected, $migrateFreshUsingReflection->invoke($this->traitObject));

        $expected = [
            '--drop-views' => false,
            '--drop-types' => false,
            '--seed' => false,
        ];

        $this->traitObject->dropViews = false;

        $this->assertEquals($expected, $migrateFreshUsingReflection->invoke($this->traitObject));
    }

    // REMOVED: Test seeding uses attributes or method overrides.
    public function testMigrateFreshUsingWithSeedAttribute(): void
    {
        $test = new SeedAttributeTestClass;

        $this->assertSame([
            '--drop-views' => false,
            '--drop-types' => false,
            '--seed' => true,
        ], $this->invokeMigrationConfiguration($test));
    }

    public function testMigrateFreshUsingWithParentSeedAttribute(): void
    {
        $test = new ChildSeedAttributeTestClass;

        $this->assertSame([
            '--drop-views' => false,
            '--drop-types' => false,
            '--seed' => true,
        ], $this->invokeMigrationConfiguration($test));
    }

    public function testMigrateFreshUsingWithSeederAttribute(): void
    {
        $test = new SeederAttributeTestClass;

        $this->assertSame([
            '--drop-views' => false,
            '--drop-types' => false,
            '--seeder' => TestSeeder::class,
        ], $this->invokeMigrationConfiguration($test));
    }

    public function testMigrateFreshUsingWithParentSeederAttribute(): void
    {
        $test = new ChildSeederAttributeTestClass;

        $this->assertSame([
            '--drop-views' => false,
            '--drop-types' => false,
            '--seeder' => TestSeeder::class,
        ], $this->invokeMigrationConfiguration($test));
    }

    #[DataProvider('unsupportedSeedingProperties')]
    public function testBothReadersRejectUnsupportedSeedingProperties(string $class, string $method, string $replacement): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($replacement);

        (new ReflectionMethod($class, $method))->invoke(new $class);
    }

    /**
     * Exercise both orders used by the migration and workbench helpers.
     */
    public static function unsupportedSeedingProperties(): iterable
    {
        foreach (['seeder', 'shouldSeed'] as $method) {
            yield "seed via {$method}" => [SeedPropertyTestClass::class, $method, '#[Seed]'];
            yield "seeder via {$method}" => [SeederPropertyTestClass::class, $method, '#[Seeder]'];
        }
    }

    private function invokeMigrationConfiguration(object $test): array
    {
        return (new ReflectionMethod($test, 'migrateFreshUsing'))->invoke($test);
    }
}

class CanConfigureMigrationCommandsTestMockClass
{
    use CanConfigureMigrationCommands;

    public bool $dropViews = false;
}

#[Seed]
class SeedAttributeTestClass
{
    use CanConfigureMigrationCommands;
}

class ChildSeedAttributeTestClass extends SeedAttributeTestClass
{
}

#[Seeder(TestSeeder::class)]
class SeederAttributeTestClass
{
    use CanConfigureMigrationCommands;
}

class ChildSeederAttributeTestClass extends SeederAttributeTestClass
{
}

class SeedPropertyTestClass extends SeederAttributeTestClass
{
    protected bool $seed = false;
}

class SeederPropertyTestClass extends SeedAttributeTestClass
{
    protected string $seeder = TestSeeder::class;
}

class TestSeeder
{
}
