<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\DiscriminatorResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\Normalization\DiscriminatorNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function dirname;

class DiscriminatorResolverTest extends TestCase
{
    #[DataProvider('modernVersions')]
    public function testMappingUrisUseSchemaScopeAndNamesUseTheEntryRegistry(string $version, string $expected): void
    {
        [$resolver, $schemas, $entry, $sources] = $this->prepare([
            'Pet' => [
                '$id' => 'models/pet.json',
                'discriminator' => ['propertyName' => 'kind', 'mapping' => [
                    'name' => 'dog.yaml',
                    'uri' => './dog.yaml',
                    'anchor' => './dog.yaml#dog',
                ]],
            ],
            'dog.yaml' => ['type' => 'object'],
        ], [
            'dog.yaml' => "type: object\n\$anchor: dog\n",
            'models/dog.yaml' => "type: object\n\$anchor: dog\n",
        ], version: $version);

        $result = $resolver->resolve($schemas->resolve($entry->get('Pet')), 'Pet');
        $this->assertSame($entry->get('dog.yaml')->address->key(), $result->mapping['name']->address->key());
        $this->assertSame($this->tempDir . '/' . $expected, $result->mapping['uri']->address->file);
        $this->assertSame($result->mapping['uri']->address->key(), $result->mapping['anchor']->address->key());
        $this->assertCount(2, $sources->documents());
    }

    /**
     * Cover schema identifiers in both supported modern feature lines.
     */
    public static function modernVersions(): array
    {
        return [['3.1.2', 'models/dog.yaml'], ['3.2.0', 'models/dog.yaml']];
    }

    public function testLegacyMappingUrisIgnoreSchemaIds(): void
    {
        [$resolver, $schemas, $entry] = $this->prepare([
            'Pet' => ['$id' => 'models/pet.json', 'discriminator' => [
                'propertyName' => 'kind', 'mapping' => ['dog' => './dog.yaml'],
            ]],
        ], ['dog.yaml' => 'type: object'], version: '3.0.3');

        $result = $resolver->resolve($schemas->resolve($entry->get('Pet')), 'Pet');
        $this->assertSame($this->tempDir . '/dog.yaml', $result->mapping['dog']->address->file);
    }

    public function testConfiguredMappingsUseTheEnclosingSchemaWithoutChangingSourceNodes(): void
    {
        $types = (new TypeMapping)->discriminator('Pet', 'custom.kind', ['200' => './dog.yaml']);
        [$resolver, $schemas, $entry, , $policies] = $this->prepare([
            'Pet' => ['$id' => 'models/pet.json', 'type' => 'object'],
        ], ['models/dog.yaml' => 'type: object'], types: $types);
        $source = $entry->get('Pet');
        $result = $resolver->resolve($schemas->resolve($source), 'Pet');

        $this->assertSame('custom.kind', $result->property);
        $this->assertSame($this->tempDir . '/models/dog.yaml', $result->mapping['200']->address->file);
        $this->assertNull($source->get('discriminator'));
        $this->assertSame($source->node, $result->rawSource->node);
        $policies->validate();
    }

    public function testErrorsRetainTheMappingEntryPointer(): void
    {
        [$resolver, $schemas, $entry] = $this->prepare([
            'Pet' => ['discriminator' => ['propertyName' => 'kind', 'mapping' => ['a/b~c' => './missing.yaml']]],
        ]);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('/components/schemas/Pet/discriminator/mapping/a~1b~0c');
        $resolver->resolve($schemas->resolve($entry->get('Pet')), 'Pet');
    }

    public function testAnEmptyOverrideMappingUsesImplicitCasesInsteadOfProviderMappings(): void
    {
        [$resolver, $schemas, $entry, $sources, $policies] = $this->prepare([
            'Pet' => ['discriminator' => ['propertyName' => 'kind', 'mapping' => ['dog' => './unused.yaml']]],
        ], types: (new TypeMapping)->discriminator('Pet', 'type'));

        $result = $resolver->resolve($schemas->resolve($entry->get('Pet')), 'Pet');
        $this->assertSame('type', $result->property);
        $this->assertSame([], $result->mapping);
        $this->assertCount(1, $sources->documents());
        $policies->validate();
    }

    /**
     * Connect real loaders, normalizers and frozen policies without an application.
     */
    private function prepare(array $schemas, array $documents = [], string $version = '3.1.2', ?TypeMapping $types = null): array
    {
        foreach ($documents as $file => $contents) {
            $this->files->ensureDirectoryExists(dirname($this->tempDir . '/' . $file));
            $this->files->put($this->tempDir . '/' . $file, $contents);
        }

        [$references, $sources] = $this->loadReferences([
            'openapi' => $version, 'components' => ['schemas' => $schemas],
        ], OpenApiSource::file('api.json'));
        $configuration = $sources->configuration;
        $policies = new TypeSelector(($types ?? new TypeMapping)->freeze($this->packageLayout(), [$configuration->entry->source => $configuration]));

        return [
            new DiscriminatorResolver($references, new DiscriminatorNormalizer, $policies),
            new SchemaResolver($references, new SchemaNormalizer),
            $references->entry()->get('components')->get('schemas'),
            $sources,
            $policies,
        ];
    }
}
