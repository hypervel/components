<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition\ExternalTypeTest;

use DateTimeImmutable;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\PackageLayout;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\Tests\SdkGenerator\Fixtures\ExternalSdk\Value as SdkValue;
use Hypervel\Tests\SdkGenerator\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class ExternalTypeTest extends TestCase
{
    public function testFreezeKeepsBidirectionalInterfaceContractsAndDependencies(): void
    {
        $builder = ExternalType::make(Mapped::class)
            ->providedBy('vendor/values', 'vendor/factories', 'vendor/values')
            ->hydrateUsing(Factory::class, 'from')
            ->serializeUsing('toString');
        $mapping = $builder->freeze($this->packageLayout('Example\Sdk', ['vendor/values' => '^1.0', 'vendor/factories' => '^2.0']));
        $builder->serializeUsing(Factory::class, 'serialize')->providedBy('vendor/later');

        $this->assertSame(Mapped::class, $mapping->class);
        $this->assertSame(Factory::class, $mapping->hydrator->class);
        $this->assertSame('from', $mapping->hydrator->name);
        $this->assertTrue($mapping->hydrator->guarantees(Mapped::class));
        $this->assertSame(Mapped::class, $mapping->serializer->class);
        $this->assertSame('toString', $mapping->serializer->name);
        $this->assertFalse($mapping->staticSerializer);
        $this->assertSame(['vendor/factories', 'vendor/values'], $mapping->packages);
    }

    public function testStaticSerializersAcceptTheMappedObjectAndBroadFactoriesRemainGuarded(): void
    {
        $mapping = ExternalType::make(Mapped::class)->providedBy('vendor/values')
            ->hydrateUsing(Factory::class, 'broad')->serializeUsing(Factory::class, 'serialize')
            ->freeze($this->packageLayout('Example\Sdk', ['vendor/values' => '*']));

        $this->assertTrue($mapping->staticSerializer);
        $this->assertFalse($mapping->hydrator->guarantees(Mapped::class));
        $this->assertSame(Factory::class, $mapping->serializer->class);
        $this->assertSame('serialize', $mapping->serializer->name);
    }

    public function testHandwrittenSdkClassesNeedNoExternalPackage(): void
    {
        $package = PackageLayout::fromDefinition(
            __DIR__ . '/../Fixtures/ExternalSdk/sdk.php',
            'Hypervel\Tests\SdkGenerator\Fixtures\ExternalSdk',
            'generated',
            $this->files,
        );
        $mapping = ExternalType::make(SdkValue::class)
            ->hydrateUsing(SdkValue::class, 'fromString')->serializeUsing('toString')
            ->freeze($package);

        $this->assertSame(SdkValue::class, $mapping->class);
        $this->assertSame([], $mapping->packages);
    }

    public function testNativePhpTypesNeedNoInventedComposerPackage(): void
    {
        $mapping = ExternalType::make(DateTimeImmutable::class)
            ->hydrateUsing(DateTimeImmutable::class, 'createFromTimestamp')->serializeUsing('getTimestamp')
            ->freeze($this->packageLayout('Example\Sdk'));

        $this->assertTrue($mapping->hydrator->guarantees(DateTimeImmutable::class));
        $this->assertSame('int', $mapping->serializer->returnType()->getName());
        $this->assertSame([], $mapping->packages);
    }

    public function testNamespaceAloneDoesNotMakeAnExternalClassHandwritten(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('outside the SDK component');

        ExternalType::make(Mapped::class)->hydrateUsing(Factory::class, 'from')->serializeUsing('toString')
            ->freeze($this->packageLayout(__NAMESPACE__));
    }

    #[DataProvider('invalidMappings')]
    public function testInvalidMappingsFailBeforeAnyFactoryIsInvoked(ExternalType $type, array $requirements, string $reason): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($reason);

        $type->freeze($this->packageLayout('Example\Sdk', $requirements));
    }

    /**
     * Supply incomplete, incompatible and undeclared external mappings.
     */
    public static function invalidMappings(): iterable
    {
        yield 'no methods' => [ExternalType::make(Mapped::class), [], 'both hydration and serialization'];
        yield 'one direction' => [ExternalType::make(Mapped::class)->hydrateUsing(Factory::class, 'from'), [], 'both hydration and serialization'];
        yield 'missing type' => [ExternalType::make('MissingMappedType')->hydrateUsing(Factory::class, 'from')->serializeUsing('toString'), [], 'Cannot resolve external type'];
        yield 'trait' => [ExternalType::make(NotAType::class)->hydrateUsing(Factory::class, 'from')->serializeUsing('toString'), [], 'not a trait'];
        yield 'scalar factory' => [ExternalType::make(Mapped::class)->hydrateUsing(Factory::class, 'scalar')->serializeUsing('toString'), [], 'cannot return the mapped object'];
        yield 'serializer argument' => [ExternalType::make(Mapped::class)->hydrateUsing(Factory::class, 'from')->serializeUsing(Factory::class, 'scalar'), [], 'does not accept'];
        yield 'undeclared dependency' => [ExternalType::make(Mapped::class)->hydrateUsing(Factory::class, 'from')->serializeUsing('toString')->providedBy('vendor/values'), [], 'must be declared directly'];
        yield 'missing provider' => [ExternalType::make(Mapped::class)->hydrateUsing(Factory::class, 'from')->serializeUsing('toString'), [], 'handwritten src directory'];
    }
}

interface Mapped
{
    /**
     * Serialize a library-defined value.
     */
    public function toString(): string;
}

trait NotAType
{
}

class Factory
{
    /**
     * Declare a precise library factory result without executing it.
     */
    public static function from(string $value): Mapped
    {
        throw new LogicException('Factories must not run during definition validation.');
    }

    /**
     * Declare a broad result that needs a generated class guard.
     */
    public static function broad(string $value): mixed
    {
        throw new LogicException('Factories must not run during definition validation.');
    }

    /**
     * Serialize through a separate library class.
     */
    public static function serialize(Mapped $value): string
    {
        throw new LogicException('Serializers must not run during definition validation.');
    }

    /**
     * Declare a scalar-only method incompatible with object construction.
     */
    public static function scalar(string $value): string
    {
        throw new LogicException('Factories must not run during definition validation.');
    }
}
