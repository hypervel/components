<?php

declare(strict_types=1);

namespace Hypervel\Tests\Data\Resolvers\DataMorphClassResolverTest;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Data\Attributes\MapInputName;
use Hypervel\Data\Attributes\PropertyForMorph;
use Hypervel\Data\Contracts\PropertyMorphableData;
use Hypervel\Data\Data;
use Hypervel\Data\DataServiceProvider;
use Hypervel\Data\Exceptions\CannotCreateAbstractClass;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Data\Fixtures\Enums\DummyBackedEnum;
use Hypervel\Tests\Data\Fixtures\SimpleData;
use stdClass;
use Stringable;

use function is_string;

class DataMorphClassResolverTest extends TestCase
{
    // Spatie's DataMorphClassResolver class is not included; creation selects the morphed class, which must be
    // a concrete subclass, so each case asserts the class from() creates.

    /**
     * Get package providers for the test application.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [DataServiceProvider::class];
    }

    public function testReturnsNullForNonAbstractClasses(): void
    {
        $this->assertSame(SimpleData::class, SimpleData::from(['string' => 'Hello'])::class);
    }

    public function testReturnsNullForNonPropertyMorphableClasses(): void
    {
        $class = new class extends Data {
            public string $name;
        };

        $this->assertSame($class::class, $class::from(['name' => 'Hello'])::class);
    }

    public function testCanResolveMorphClassBasedOnProperties(): void
    {
        $this->assertInstanceOf(
            TestMorphableUserData::class,
            TestAbstractMorphableData::from(['type' => 'user']),
        );
    }

    public function testCanResolveMorphClassWithMappedInputNames(): void
    {
        $this->assertInstanceOf(
            TestMorphablePostData::class,
            TestAbstractMorphableDataWithMappedInputName::from(['type_for_morph' => 'post']),
        );
    }

    public function testCanResolveMorphClassWithBackedEnumType(): void
    {
        $this->assertInstanceOf(
            TestMorphableFooData::class,
            TestAbstractMorphableDataWithBackedEnum::from(['type' => DummyBackedEnum::FOO]),
        );
    }

    public function testCanResolveMorphClassWithBackedEnumTypeUsingDefaultValue(): void
    {
        $this->assertInstanceOf(
            TestMorphableDefaultBooData::class,
            TestAbstractMorphableDataWithDefaultValue::from([]),
        );
    }

    public function testCanResolveMorphClassWithBackedEnumTypeIgnoringDefaultValue(): void
    {
        $this->assertInstanceOf(
            TestMorphableNullableFooData::class,
            TestAbstractMorphableDataWithNullableBackedEnum::from(['type' => DummyBackedEnum::FOO]),
        );
    }

    public function testCanResolveMorphClassWithUnitEnumType(): void
    {
        $this->assertInstanceOf(
            TestMorphableUnitFooData::class,
            TestAbstractMorphableDataWithUnitEnum::from(['type' => TestMorphUnitEnum::Foo]),
        );
    }

    public function testNormalizesStringableArrayAndObjectMorphValues(): void
    {
        $value = new class implements Stringable {
            /**
             * Convert the value to a discriminator string.
             */
            public function __toString(): string
            {
                return 'user';
            }
        };

        $this->assertInstanceOf(
            TestMorphableStringableUserData::class,
            TestAbstractMorphableDataWithStringableInput::from(['type' => $value]),
        );

        foreach ([['user'], new stdClass] as $invalid) {
            try {
                TestAbstractMorphableDataWithStringableInput::from(['type' => $invalid]);
                $this->fail('Expected CannotCreateAbstractClass.');
            } catch (CannotCreateAbstractClass) {
            }
        }
    }

    public function testCanResolveMorphClassWithIntBackedEnumType(): void
    {
        $this->assertInstanceOf(
            TestMorphableIntEnumOneData::class,
            TestAbstractMorphableDataWithIntBackedEnum::from(['size' => 1]),
        );
        $this->assertInstanceOf(
            TestMorphableIntEnumOneData::class,
            TestAbstractMorphableDataWithIntBackedEnum::from(['size' => true]),
        );
        $this->assertInstanceOf(
            TestMorphableIntEnumTwoData::class,
            TestAbstractMorphableDataWithIntBackedEnum::from(['size' => '2']),
        );

        foreach (['small', '1.5'] as $invalid) {
            try {
                TestAbstractMorphableDataWithIntBackedEnum::from(['size' => $invalid]);
                $this->fail('Expected CannotCreateAbstractClass.');
            } catch (CannotCreateAbstractClass) {
            }
        }
    }

    public function testPreservesAcceptedUnionMorphValuesBeforeEnumCoercion(): void
    {
        $this->assertInstanceOf(
            TestMorphableUnionSecondEnumData::class,
            TestAbstractMorphableDataWithUnionEnums::from(['type' => TestMorphIntBackedEnum::One]),
        );
        $this->assertInstanceOf(
            TestMorphableUnionStringData::class,
            TestAbstractMorphableDataWithEnumOrString::from(['type' => 'custom']),
        );
        $this->assertInstanceOf(
            TestMorphableUnionStringData::class,
            TestAbstractMorphableDataWithEnumOrString::from(['type' => 'foo']),
        );
    }
}

abstract class TestAbstractMorphableData extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    public string $type;

    /**
     * Get the subclass for the given properties.
     */
    public static function morph(array $properties): ?string
    {
        return $properties['type'] === 'user' ? TestMorphableUserData::class : null;
    }
}

class TestMorphableUserData extends TestAbstractMorphableData
{
}

abstract class TestAbstractMorphableDataWithMappedInputName extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    #[MapInputName('type_for_morph')]
    public string $type;

    /**
     * Get the subclass for the given properties.
     */
    public static function morph(array $properties): ?string
    {
        return $properties['type'] === 'post' ? TestMorphablePostData::class : null;
    }
}

class TestMorphablePostData extends TestAbstractMorphableDataWithMappedInputName
{
}

abstract class TestAbstractMorphableDataWithBackedEnum extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    public DummyBackedEnum $type;

    /**
     * Get the subclass for the given properties.
     */
    public static function morph(array $properties): ?string
    {
        return $properties['type'] === DummyBackedEnum::FOO ? TestMorphableFooData::class : null;
    }
}

class TestMorphableFooData extends TestAbstractMorphableDataWithBackedEnum
{
}

abstract class TestAbstractMorphableDataWithDefaultValue extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    public DummyBackedEnum $type = DummyBackedEnum::BOO;

    /**
     * Get the subclass for the given properties.
     */
    public static function morph(array $properties): ?string
    {
        return $properties['type'] === DummyBackedEnum::BOO ? TestMorphableDefaultBooData::class : null;
    }
}

class TestMorphableDefaultBooData extends TestAbstractMorphableDataWithDefaultValue
{
}

abstract class TestAbstractMorphableDataWithNullableBackedEnum extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    public ?DummyBackedEnum $type = null;

    /**
     * Get the subclass for the given properties.
     */
    public static function morph(array $properties): ?string
    {
        return $properties['type'] === DummyBackedEnum::FOO ? TestMorphableNullableFooData::class : null;
    }
}

class TestMorphableNullableFooData extends TestAbstractMorphableDataWithNullableBackedEnum
{
}

enum TestMorphUnitEnum
{
    case Foo;
    case Boo;
}

abstract class TestAbstractMorphableDataWithUnitEnum extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    public TestMorphUnitEnum $type;

    /**
     * Get the subclass for the given unit enum discriminator.
     */
    public static function morph(array $properties): ?string
    {
        return $properties['type'] === TestMorphUnitEnum::Foo ? TestMorphableUnitFooData::class : null;
    }
}

class TestMorphableUnitFooData extends TestAbstractMorphableDataWithUnitEnum
{
}

abstract class TestAbstractMorphableDataWithStringableInput extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    public string $type;

    /**
     * Get the subclass for the normalized string discriminator.
     */
    public static function morph(array $properties): ?string
    {
        return self::resolveClass($properties['type']);
    }

    /**
     * Enforce a nullable string discriminator type and resolve the concrete class.
     */
    protected static function resolveClass(?string $type): ?string
    {
        return $type === 'user' ? TestMorphableStringableUserData::class : null;
    }
}

class TestMorphableStringableUserData extends TestAbstractMorphableDataWithStringableInput
{
}

enum TestMorphIntBackedEnum: int
{
    case One = 1;
    case Two = 2;
}

abstract class TestAbstractMorphableDataWithIntBackedEnum extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    public TestMorphIntBackedEnum $size;

    /**
     * Get the subclass for the normalized int-backed enum discriminator.
     */
    public static function morph(array $properties): ?string
    {
        return match ($properties['size']?->name) {
            'One' => TestMorphableIntEnumOneData::class,
            'Two' => TestMorphableIntEnumTwoData::class,
            default => null,
        };
    }
}

class TestMorphableIntEnumOneData extends TestAbstractMorphableDataWithIntBackedEnum
{
}

class TestMorphableIntEnumTwoData extends TestAbstractMorphableDataWithIntBackedEnum
{
}

abstract class TestAbstractMorphableDataWithUnionEnums extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    public DummyBackedEnum|TestMorphIntBackedEnum $type;

    /**
     * Get the subclass for an accepted enum union discriminator.
     */
    public static function morph(array $properties): ?string
    {
        return $properties['type'] === TestMorphIntBackedEnum::One
            ? TestMorphableUnionSecondEnumData::class
            : null;
    }
}

class TestMorphableUnionSecondEnumData extends TestAbstractMorphableDataWithUnionEnums
{
}

abstract class TestAbstractMorphableDataWithEnumOrString extends Data implements PropertyMorphableData
{
    #[PropertyForMorph]
    public DummyBackedEnum|string $type;

    /**
     * Get the subclass when the string branch is preserved directly.
     */
    public static function morph(array $properties): ?string
    {
        return is_string($properties['type'])
            ? TestMorphableUnionStringData::class
            : null;
    }
}

class TestMorphableUnionStringData extends TestAbstractMorphableDataWithEnumOrString
{
}
