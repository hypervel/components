<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\Saloon\Enums\Method;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;

class NamingTest extends TestCase
{
    public function testFreezePreservesExactNamesAndDoesNotRunTheNamingCallback(): void
    {
        $resolver = static function (string $name, NameKind $kind, SourceNode $source): ?string {
            throw new LogicException('Naming callbacks run after source normalization.');
        };
        $builder = (new Naming)->schema('pet', 'PetData')
            ->operation('listPets', 'ListAvailablePets', path: '/pets', method: Method::GET)
            ->resource(ResourcePath::make('Apps', 'V1'), 'AppsV1Resource')
            ->property('pet', 'display.name', 'displayName')->resolveUsing($resolver);
        $configuration = $builder->freeze('/sdk/sdk.php', []);
        $builder->schema('other', 'OtherData')->resolveUsing(static fn (): ?string => null);

        $this->assertSame([['schema' => 'pet', 'name' => 'PetData', 'source' => null]], $configuration->schemas);
        $this->assertSame([['operation' => 'listPets', 'name' => 'ListAvailablePets', 'source' => null, 'path' => '/pets', 'method' => 'GET']], $configuration->operations);
        $this->assertSame(['Apps', 'V1'], $configuration->resources[0]['resource']->segments);
        $this->assertSame([['schema' => 'pet', 'property' => 'display.name', 'name' => 'displayName', 'source' => null]], $configuration->properties);
        $this->assertSame($resolver, $configuration->resolver);
    }

    public function testLiteralResourceLabelsAreNotSplitIntoHierarchySegments(): void
    {
        $configuration = (new Naming)->resource('Apps/V1', 'LiteralResource')
            ->resource(ResourcePath::make('Apps', 'V1'), 'NestedResource')
            ->freeze('/sdk/sdk.php', []);

        $this->assertSame(['Apps/V1'], $configuration->resources[0]['resource']->segments);
        $this->assertSame(['Apps', 'V1'], $configuration->resources[1]['resource']->segments);
    }

    public function testOperationOccurrencesCanHaveSeparateNamesAndPropertyKeywordsRemainValid(): void
    {
        $configuration = (new Naming)->operation('list', 'ListPets', path: '/pets')
            ->operation('list', 'ListDogs', path: '/dogs', method: 'GET')
            ->operation('list', 'QueryDogs', path: '/dogs', method: Method::QUERY)
            ->property('pet', '', 'default')->property('pet', 'class', 'class')
            ->freeze('/sdk/sdk.php', []);

        $this->assertSame(['ListPets', 'ListDogs', 'QueryDogs'], array_column($configuration->operations, 'name'));
        $this->assertSame(['default', 'class'], array_column($configuration->properties, 'name'));
        $this->assertSame('', $configuration->properties[0]['property']);
    }

    #[DataProvider('invalidNaming')]
    public function testInvalidNamesAndDuplicateRegistrationsFailDuringFreezing(Naming $naming, string $reason): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($reason);
        $this->expectExceptionMessage('/sdk/sdk.php');

        $naming->freeze('/sdk/sdk.php', []);
    }

    /**
     * Supply invalid PHP targets and contradictory exact naming registrations.
     */
    public static function invalidNaming(): iterable
    {
        yield 'qualified class target' => [(new Naming)->schema('Pet', 'Data\Pet'), 'Invalid schema PHP name'];
        yield 'reserved class' => [(new Naming)->operation('list', 'class'), 'Invalid operation PHP name'];
        yield 'magic constant' => [(new Naming)->resource('Pets', '__cLaSs__'), 'Invalid resource PHP name'];
        yield 'this property' => [(new Naming)->property('Pet', 'value', 'this'), 'Invalid property PHP name'];
        yield 'missing source' => [(new Naming)->schema('Pet', 'PetData', source: 'missing'), 'Naming source [missing]'];
        yield 'duplicate schema' => [(new Naming)->schema('Pet', 'PetData')->schema('Pet', 'PetInput'), 'Duplicate schema naming rule'];
        yield 'duplicate operation' => [(new Naming)->operation('list', 'ListPets', method: Method::GET)->operation('list', 'Other', method: 'GET'), 'Duplicate operation naming rule'];
        yield 'duplicate resource' => [(new Naming)->resource('Pets', 'PetsResource')->resource(ResourcePath::make('Pets'), 'Other'), 'Duplicate resource naming rule'];
        yield 'duplicate property' => [(new Naming)->property('Pet', 'name', 'name')->property('Pet', 'name', 'label'), 'Duplicate property naming rule'];
        yield 'invalid path' => [(new Naming)->operation('list', 'ListPets', path: 'pets'), 'must start with [/]'];
        yield 'invalid method' => [(new Naming)->operation('list', 'ListPets', method: 'GET /'), 'Invalid operation naming method'];
    }
}
