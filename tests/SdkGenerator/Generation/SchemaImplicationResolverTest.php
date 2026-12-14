<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\SchemaImplicationResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaTypeResolver;
use Hypervel\SdkGenerator\OpenApi\SourceRepository;
use Hypervel\SdkGenerator\OpenApi\SourceStructure;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_reverse;

class SchemaImplicationResolverTest extends TestCase
{
    public function testCyclesNeedAProvedExitAndDoNotCacheFailedQueries(): void
    {
        [$resolver, $schemas] = $this->prepare([
            'A' => ['anyOf' => [['$ref' => '#/components/schemas/B'], ['$ref' => '#/components/schemas/Known']]],
            'B' => ['anyOf' => [['$ref' => '#/components/schemas/A']]],
            'Known' => ['type' => 'string'],
        ]);
        $queries = [$schemas->get('A'), $schemas->get('B')];
        $known = [SchemaTypeResolver::key($schemas->get('Known'), false) => true];

        $this->assertSame([], $resolver->resolve($queries, []));

        foreach ([$queries, array_reverse($queries)] as $order) {
            $proved = $resolver->resolve($order, $known);

            foreach ($queries as $query) {
                $this->assertArrayHasKey(SchemaTypeResolver::key($query, false), $proved);
            }
        }

        $this->assertSame([], $resolver->resolve($queries, []));
    }

    public function testEveryConjunctionAndAlternativeGroupNeedsProof(): void
    {
        [$resolver, $schemas, , $sources] = $this->prepare([
            'First' => ['type' => 'string'],
            'Second' => ['type' => 'integer'],
            'Combined' => ['allOf' => [['$ref' => '#/components/schemas/First']], 'anyOf' => [['$ref' => '#/components/schemas/Second'], ['$ref' => 'unused.json']]],
            'True' => true,
            'False' => false,
        ]);
        $query = $schemas->get('Combined');
        $known = [SchemaTypeResolver::key($schemas->get('First'), false) => true];

        $this->assertArrayNotHasKey(SchemaTypeResolver::key($query, false), $resolver->resolve([$query], $known));
        $known[SchemaTypeResolver::key($schemas->get('Second'), false)] = true;
        $this->assertArrayHasKey(SchemaTypeResolver::key($query, false), $resolver->resolve([$query], $known));
        $this->assertArrayHasKey(SchemaTypeResolver::key($schemas->get('True'), false), $resolver->resolve([$schemas->get('True')], []));
        $this->assertSame([], $resolver->resolve([$schemas->get('False')], []));
        $this->assertCount(1, $sources->documents());
    }

    #[DataProvider('aliasPolicies')]
    public function testAliasPoliciesAreBoundariesWithoutBecomingEligible(TypeMapping $types): void
    {
        [$resolver, $schemas, $policies] = $this->prepare([
            'Color' => ['type' => 'string', 'enum' => ['red', 'blue']],
            'Alias' => ['$ref' => '#/components/schemas/Color'],
        ], $types);
        $known = [SchemaTypeResolver::key($schemas->get('Color'), false) => true];
        $proved = $resolver->resolve([$schemas->get('Alias')], $known);

        $this->assertArrayNotHasKey(SchemaTypeResolver::key($schemas->get('Alias'), false), $proved);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible schema');
        $policies->validate();
    }

    /**
     * Preserve each kind of named conversion customization during inspection.
     */
    public static function aliasPolicies(): iterable
    {
        yield [(new TypeMapping)->schema('Alias', 'string')];
        yield [(new TypeMapping)->enum('Alias', EnumMode::Open)];
        yield [(new TypeMapping)->discriminator('Alias', 'kind')];
    }

    public function testFailedSharedGraphsVisitDependenciesOnce(): void
    {
        $definitions = ['Leaf' => ['type' => 'string']];
        $previous = 'Leaf';
        $depth = 20;

        for ($index = 0; $index < $depth; ++$index) {
            $reference = ['$ref' => '#/components/schemas/' . $previous];
            $previous = 'Layer' . $index;
            $definitions[$previous] = ['anyOf' => [$reference, $reference]];
        }

        [$resolver, $schemas, , , $references] = $this->prepare($definitions);
        $this->assertSame([], $resolver->resolve([$schemas->get($previous)], []));
        $this->assertSame(2 * $depth, $references->finds);
    }

    /**
     * Build the actual proof resolver without replacing reference behavior.
     */
    private function prepare(array $schemas, ?TypeMapping $types = null): array
    {
        $this->writeDocument('api.json', ['openapi' => '3.1.2', 'components' => ['schemas' => $schemas]]);
        $definition = $this->tempDir . '/sdk.php';
        $configuration = OpenApiSource::file('api.json')->freeze($definition);
        $sources = new SourceRepository($configuration, new DocumentLoader($this->files, new YamlLoader));
        $references = new ImplicationCountingReferences($sources, new SourceStructure);
        $schemas = $references->entry()->get('components')->get('schemas');
        $policies = new TypeSelector(($types ?? new TypeMapping)->freeze($this->packageLayout(), [$configuration->entry->source => $configuration]));

        return [
            new SchemaImplicationResolver($references, new SchemaResolver($references, new SchemaNormalizer), $policies),
            $schemas,
            $policies,
            $sources,
            $references,
        ];
    }
}

class ImplicationCountingReferences extends ReferenceResolver
{
    public int $finds = 0;

    /**
     * Count inspection work while retaining normal no-fetch reference semantics.
     */
    public function find(SourceTarget $reference, ReferenceKind $kind): ?SourceTarget
    {
        ++$this->finds;

        return parent::find($reference, $kind);
    }
}
