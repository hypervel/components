<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SourceRepository;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;
use function array_reverse;

class SchemaAncestryTest extends TestCase
{
    #[DataProvider('featureLines')]
    public function testFindsTransitiveNamedDescendantsAndAliasesButNotValueReferences(string $version, string $prefix): void
    {
        [$ancestry, $schemas] = $this->prepare([
            'Pet' => ['type' => 'object'],
            'Dog' => ['allOf' => [['$ref' => $prefix . 'Pet'], ['type' => 'object']]],
            'Puppy' => ['allOf' => [['$ref' => $prefix . 'Dog']]],
            'Newborn' => ['allOf' => [['$ref' => $prefix . 'Puppy']]],
            'DogAlias' => ['$ref' => $prefix . 'Dog'],
            'RestrictedDog' => ['$ref' => $prefix . 'Dog', 'required' => ['trace'], 'properties' => ['trace' => ['type' => 'string']]],
            'PetAlias' => ['$ref' => $prefix . 'Pet'],
            'Cat' => ['allOf' => [['$ref' => $prefix . 'Pet']]],
            'Box' => ['type' => 'object', 'properties' => ['pet' => ['$ref' => $prefix . 'Pet']]],
        ], version: $version);

        $this->assertSame(['Cat', 'Dog', 'DogAlias', 'Newborn', 'PetAlias', 'Puppy', 'RestrictedDog'], array_keys($ancestry->descendants($schemas->get('Pet'))));
        $this->assertSame(['DogAlias', 'Newborn', 'Puppy', 'RestrictedDog'], array_keys($ancestry->descendants($schemas->get('Dog'))));
        $this->assertSame(['Newborn', 'Puppy', 'RestrictedDog'], array_keys($ancestry->descendants($schemas->get('DogAlias'))));
        $this->assertSame(['DogAlias', 'Newborn', 'Puppy'], array_keys($ancestry->descendants($schemas->get('RestrictedDog'))));
        $this->assertSame(
            [$schemas->get('RestrictedDog')->address->key(), $schemas->get('Dog')->address->key()],
            array_keys($ancestry->referenceChain($schemas->get('RestrictedDog'))),
        );
        $this->assertSame(['Dog', 'DogAlias'], array_keys($ancestry->namedReferenceChain($schemas->get('DogAlias'))));
    }

    /**
     * Cover both component registries and legacy reference semantics.
     */
    public static function featureLines(): array
    {
        return [['2.0', '#/definitions/'], ['3.0.3', '#/components/schemas/'], ['3.1.2', '#/components/schemas/']];
    }

    public function testConjunctionAndDescendantDiscoveryHaveSeparateLoadingBoundaries(): void
    {
        [$ancestry, $schemas, $sources] = $this->prepare([
            'Pet' => ['type' => 'object', 'properties' => ['trace' => ['type' => 'string']]],
            'Dog' => ['$ref' => 'dog.yaml'],
            'Other' => ['$ref' => 'other.yaml'],
        ], [
            'dog.yaml' => "allOf:\n  - \$ref: api.json#/components/schemas/Pet\nproperties:\n  child:\n    \$ref: missing.yaml\n",
            'other.yaml' => "type: object\nproperties: not-a-map\n",
        ]);

        $this->assertCount(1, $sources->documents());
        $conjunction = $ancestry->conjunction($schemas->get('Dog'));
        $this->assertCount(2, $sources->documents());
        $this->assertSame(['Dog'], array_keys($ancestry->namedReferenceChain($schemas->get('Dog'))));
        $this->assertCount(2, $sources->documents());
        $this->assertArrayHasKey($schemas->get('Pet')->address->key(), $conjunction);
        $this->assertArrayNotHasKey($schemas->get('Pet')->get('properties')->get('trace')->address->key(), $conjunction);
        $this->assertSame(['Dog'], array_keys($ancestry->descendants($schemas->get('Pet'))));
        $this->assertCount(3, $sources->documents());
        $this->assertArrayNotHasKey($this->tempDir . '/missing.yaml', $sources->documents());
    }

    public function testOpaqueAncestryDoesNotMakeAComponentAnImplicitDescendant(): void
    {
        [$ancestry, $schemas] = $this->prepare([
            'Pet' => ['type' => 'object'],
            'Custom' => ['$schema' => 'https://provider.example/custom', 'allOf' => [['$ref' => '#/components/schemas/Pet']]],
            'CustomAlias' => ['$ref' => '#/components/schemas/Custom'],
        ]);

        $this->assertSame([], $ancestry->descendants($schemas->get('Pet')));
        $this->assertSame(
            [$schemas->get('Custom')->address->key()],
            array_keys($ancestry->conjunction($schemas->get('Custom'))),
        );
    }

    public function testCyclicAncestryTerminatesWithoutReturningTheBaseAsItsOwnDescendant(): void
    {
        [$ancestry, $schemas] = $this->prepare([
            'First' => ['allOf' => [['$ref' => '#/components/schemas/Second']]],
            'Second' => ['allOf' => [['$ref' => '#/components/schemas/First']]],
        ]);

        $this->assertSame(['Second'], array_keys($ancestry->descendants($schemas->get('First'))));
        $this->assertSame(['First'], array_keys($ancestry->descendants($schemas->get('Second'))));
        $this->assertCount(4, $ancestry->conjunction($schemas->get('First')));
    }

    public function testReferenceCyclesKeepBothNamesInTheConcreteChain(): void
    {
        [$ancestry, $schemas] = $this->prepare([
            'First' => ['$ref' => '#/components/schemas/Second'],
            'Second' => ['$ref' => '#/components/schemas/First'],
            'Child' => ['allOf' => [['$ref' => '#/components/schemas/Second']]],
        ]);

        $this->assertSame(
            [$schemas->get('First')->address->key(), $schemas->get('Second')->address->key()],
            array_keys($ancestry->referenceChain($schemas->get('First'))),
        );
        $this->assertSame(['Child'], array_keys($ancestry->descendants($schemas->get('First'))));
        $this->assertSame(['Child'], array_keys($ancestry->descendants($schemas->get('Second'))));
        $this->assertSame(['First', 'Second'], array_keys($ancestry->namedReferenceChain($schemas->get('First'))));
    }

    public function testMostSpecificOwnerIsIndependentOfCandidateOrder(): void
    {
        [$ancestry, $schemas] = $this->prepare([
            'Pet' => ['type' => 'object'],
            'Dog' => ['allOf' => [['$ref' => '#/components/schemas/Pet']]],
            'Alias' => ['$ref' => '#/components/schemas/Dog'],
        ]);
        $candidates = [$schemas->get('Pet'), $schemas->get('Alias'), $schemas->get('Dog')];

        $this->assertSame($schemas->get('Alias')->node, $ancestry->mostSpecific($candidates)->node);
        $this->assertSame($schemas->get('Alias')->node, $ancestry->mostSpecific(array_reverse($candidates))->node);
    }

    #[DataProvider('competingOwners')]
    public function testUnrelatedOrCyclicOwnersCannotSelectADispatcher(array $definitions): void
    {
        [$ancestry, $schemas] = $this->prepare($definitions);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('No unique most-specific schema');
        $ancestry->mostSpecific([$schemas->get('First'), $schemas->get('Second')]);
    }

    /**
     * Require a strict ordering between competing declarations.
     */
    public static function competingOwners(): array
    {
        return [
            [['First' => ['type' => 'object'], 'Second' => ['type' => 'object']]],
            [[
                'First' => ['allOf' => [['$ref' => '#/components/schemas/Second']]],
                'Second' => ['allOf' => [['$ref' => '#/components/schemas/First']]],
            ]],
        ];
    }

    /**
     * Build the real source pipeline without normalizing child values.
     *
     * @return array{SchemaAncestry, SourceTarget, SourceRepository}
     */
    private function prepare(array $schemas, array $documents = [], string $version = '3.1.2'): array
    {
        $document = $version === '2.0'
            ? ['swagger' => $version, 'definitions' => $schemas]
            : ['openapi' => $version, 'components' => ['schemas' => $schemas]];
        foreach ($documents as $file => $contents) {
            $this->files->put($this->tempDir . '/' . $file, $contents);
        }

        [$references, $sources] = $this->loadReferences($document, OpenApiSource::file('api.json'));
        $entry = $references->entry();

        return [
            new SchemaAncestry($references, new SchemaResolver($references, new SchemaNormalizer)),
            $version === '2.0' ? $entry->get('definitions') : $entry->get('components')->get('schemas'),
            $sources,
        ];
    }
}
