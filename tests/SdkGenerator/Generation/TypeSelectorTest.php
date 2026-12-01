<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceKind;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class TypeSelectorTest extends TestCase
{
    protected array $sources;

    /**
     * Create two source contexts sharing component-local documents.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files->put($this->tempDir . '/api.json', '{}');
        $this->files->put($this->tempDir . '/common.json', '{}');
        $this->sources = [
            'legacy' => OpenApiSource::file('api.json')->key('legacy')->freeze($this->tempDir . '/sdk.php'),
            'current' => OpenApiSource::file('api.json')->key('current')->freeze($this->tempDir . '/sdk.php'),
        ];
    }

    public function testHighestPriorityWinsAndOverriddenRulesStillCountAsUsed(): void
    {
        $types = (new TypeMapping)->format('id', 'int')->schema('Value', 'string')
            ->pointer('/components/schemas/Value', 'float')
            ->extension('x-id', true, 'bool');
        $selector = $this->selector($types);
        $schema = $this->schema('/components/schemas/Value', ['format' => 'id', 'x-id' => true]);

        $this->assertSame('float', $selector->select($schema, $this->references())->type);
        $selector->validate();

        $extension = $this->selector((new TypeMapping)->format('id', 'int')->extension('x-id', true, 'bool'));
        $this->assertSame('bool', $extension->select($schema, $this->references())->type);
        $extension->validate();
    }

    public function testSourceAndFileQualificationsKeepSharedSchemaMappingsIndependent(): void
    {
        $selector = $this->selector((new TypeMapping)->pointer('', 'mixed')
            ->pointer('', 'array', file: 'common.json')
            ->pointer('', 'string', source: 'legacy', file: 'common.json'));

        $legacy = $this->references();
        $current = $this->references('current');
        $this->assertSame('mixed', $selector->select($this->schema('', []), $legacy)->type);
        $this->assertSame('string', $selector->select($legacy->resolveUri('common.json', $legacy->entry(), ReferenceKind::Schema), $legacy)->type);
        $this->assertSame('array', $selector->select($current->resolveUri('common.json', $current->entry(), ReferenceKind::Schema), $current)->type);
        $selector->validate();
    }

    public function testMappingInspectionDoesNotMakeDiscardedRulesEligible(): void
    {
        $selector = $this->selector((new TypeMapping)->schema('Discarded', 'string', 'legacy'));
        $this->assertTrue($selector->hasMapping($this->schema('/components/schemas/Discarded', []), $this->references()));
        $this->assertFalse($selector->hasMapping($this->schema('/components/schemas/Discarded', [], source: 'current'), $this->references('current')));
        $this->assertFalse($selector->hasMapping($this->schema('/components/schemas/Other', []), $this->references()));
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('schema [Discarded] for source [legacy]');
        $selector->validate();
    }

    public function testInspectionHonorsOpaqueBoundariesWithoutResolvingUnusedConflicts(): void
    {
        $selector = $this->selector((new TypeMapping)->extension('x-first', true, 'int')->extension('x-second', true, 'string'));
        $source = $this->schema('/components/schemas/Value', ['x-first' => true, 'x-second' => true]);
        $this->assertTrue($selector->hasMapping($source, $this->references()));
        $this->assertFalse($selector->hasMapping($source, $this->references(opaque: true)));
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Competing type rules');
        $selector->select($source, $this->references());
    }

    public function testBooleanChildInspectionKeepsItsOwnNameAndInheritedDialect(): void
    {
        $references = $this->references(opaque: true);
        $parent = $references->entry()->get('components')->get('schemas')->get('Value');
        $target = $parent->get('items');
        $named = $this->selector((new TypeMapping)->schema('Value', 'int'));
        $exact = $this->selector((new TypeMapping)->pointer('/components/schemas/Value/items', 'string'));

        $this->assertFalse($references->scope($target)->isSupported());
        $this->assertFalse($named->hasMapping($target, $references));
        $this->assertTrue($exact->hasMapping($target, $references));
        $this->assertFalse($exact->isUnconstrained($target, $references));
        $this->assertTrue($named->isUnconstrained($target, $references));
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible schema');
        $exact->validate();
    }

    public function testCompetingExtensionsRequireAnExactOverride(): void
    {
        $types = (new TypeMapping)->extension('x-first', true, 'int')->extension('x-second', true, 'string');
        $selector = $this->selector($types);
        $schema = $this->schema('', ['x-first' => true, 'x-second' => true]);

        try {
            $selector->select($schema, $this->references());
            $this->fail('Competing extension types must fail.');
        } catch (InvalidDefinitionException $exception) {
            $this->assertStringContainsString('Competing type rules', $exception->getMessage());
            $this->assertStringContainsString('x-first', $exception->getMessage());
            $this->assertStringContainsString('x-second', $exception->getMessage());
        }

        $resolved = $this->selector($types->pointer('', 'int|string'));
        $this->assertSame('int|string', $resolved->select($schema, $this->references())->type);
        $resolved->validate();
    }

    public function testOpaqueSchemasOnlyAcceptExactMappings(): void
    {
        $schema = $this->schema('/components/schemas/Value', ['format' => 'special', 'x-value' => true]);
        $broad = $this->selector((new TypeMapping)->format('special', 'string')->extension('x-value', true, 'string'));

        $this->assertNull($broad->select($schema, $this->references(opaque: true)));
        $exact = $this->selector((new TypeMapping)->schema('Value', 'mixed'));
        $this->assertSame('mixed', $exact->select($schema, $this->references(opaque: true))->type);
        $exact->validate();

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible schema');
        $broad->validate();
    }

    public function testKnownNonSchemaPositionsGetATargetKindError(): void
    {
        $selector = $this->selector((new TypeMapping)->pointer('/paths/~1pets/get/responses/200', 'mixed'));
        $response = $this->schema('/paths/~1pets/get/responses/200', ['description' => 'OK']);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('non-schema position');

        $selector->rejectNonSchema($response, $this->tempDir . '/api.json');
    }

    public function testSwaggerInlineTypeRulesUseRealParameterAndItemPointers(): void
    {
        $selector = $this->selector((new TypeMapping)->pointer('/parameters/ids', 'array')->pointer('/parameters/ids/items', 'int|string'));
        $source = $this->schema('/parameters/ids', [
            'name' => 'ids', 'in' => 'query', 'required' => true,
            'type' => 'array', 'items' => ['type' => 'string'],
        ]);
        $normalizer = new SchemaNormalizer;
        $schema = $normalizer->normalizeInline($source);
        $item = $normalizer->normalizeInline($schema->items);

        $references = $this->references();
        $this->assertSame('array', $selector->select($schema->rawSource, $references)->type);
        $this->assertSame('int|string', $selector->select($item->rawSource, $references)->type);
        $selector->validate();
    }

    public function testBodyParameterTypeRulesTargetTheSchemaRatherThanItsContainer(): void
    {
        $source = $this->schema('/parameters/body', ['name' => 'body', 'in' => 'body', 'required' => true, 'schema' => ['type' => 'string']]);
        $selector = $this->selector((new TypeMapping)->pointer('/parameters/body/schema', 'int|string'));
        $selector->rejectNonSchema($source, $this->tempDir . '/api.json');
        $schema = (new SchemaNormalizer)->normalize($source->get('schema'), OpenApiVersion::Swagger20);

        $this->assertSame('int|string', $selector->select($schema->rawSource, $this->references())->type);
        $selector->validate();

        $invalid = $this->selector((new TypeMapping)->pointer('/parameters/body', 'mixed'));
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('non-schema position');
        $invalid->rejectNonSchema($source, $this->tempDir . '/api.json');
    }

    public function testScopedEnumAndDiscriminatorPoliciesOverrideDefaults(): void
    {
        $selector = $this->selector((new TypeMapping)->enum('Status', EnumMode::Open)
            ->enum('Status', EnumMode::Scalar, 'legacy')
            ->discriminator('Pet', 'kind')->discriminator('Pet', 'type', ['cat' => 'Cat'], 'legacy'));

        $registry = $this->references()->registry();
        $this->assertSame(EnumMode::Scalar, $selector->enumMode($this->schema('/components/schemas/Status', []), $registry));
        $this->assertSame(EnumMode::Open, $selector->enumMode($this->schema('/components/schemas/Status', [], 'current'), $registry));
        $this->assertNull($selector->enumMode($this->schema('/components/schemas/Other', []), $registry));
        $this->assertSame('type', $selector->discriminator('Pet', 'legacy')['property']);
        $this->assertSame(['cat' => 'Cat'], $selector->discriminator('Pet', 'legacy')['mapping']);
        $this->assertSame('kind', $selector->discriminator('Pet', 'current')['property']);
        $selector->validate();
    }

    public function testEnumPointersOverrideNamesAndCountEveryEligibleScope(): void
    {
        $selector = $this->selector((new TypeMapping)->enum('Status', EnumMode::Native)
            ->enumAt('/components/schemas/Status', EnumMode::Open)
            ->enumAt('/components/schemas/Status', EnumMode::Scalar, source: 'legacy')
            ->enumAt('/components/schemas/Status', EnumMode::Native, file: 'api.json'));
        $references = $this->references();
        $schema = $this->schema('/components/schemas/Status', []);

        $this->assertTrue($selector->hasPolicy($schema, $references));
        $this->assertFalse($selector->hasMapping($schema, $references));
        $this->assertSame(EnumMode::Native, $selector->enumMode($schema, $references->registry()));
        $selector->validate();
    }

    public function testEnumPointerInspectionDoesNotCountAnUnconsumedPolicy(): void
    {
        $selector = $this->selector((new TypeMapping)->enumAt('/properties/value', EnumMode::Open, file: 'common.json'));
        $this->writeDocument('common.json', ['properties' => ['value' => ['enum' => ['ready']]]]);
        $references = $this->references();
        $target = $references->at(new SourceAddress($this->tempDir . '/common.json', '/properties/value'), ReferenceKind::Schema);

        $this->assertTrue($selector->hasPolicy($target, $references));
        $this->assertFalse($selector->hasPolicy($this->schema('/properties/value', []), $references));
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible schema');
        $selector->validate();
    }

    public function testEnumPoliciesCanTargetInlineAndExternalRootValues(): void
    {
        $selector = $this->selector((new TypeMapping)->enumAt('/properties/value', EnumMode::Open)
            ->enumAt('', EnumMode::Scalar, file: 'common.json', source: 'current'));
        $registry = $this->references()->registry();

        $this->assertSame(EnumMode::Open, $selector->enumMode($this->schema('/properties/value', []), $registry));
        $this->assertNull($selector->enumMode($this->schema('', [], file: 'common.json'), $registry));
        $this->assertSame(EnumMode::Scalar, $selector->enumMode($this->schema('', [], 'current', 'common.json'), $registry));
        $selector->validate();
    }

    public function testEnumPointersCannotTargetConsumedNonSchemaContainers(): void
    {
        $selector = $this->selector((new TypeMapping)->enumAt('/paths', EnumMode::Open));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('enum pointer [/paths]');
        $this->expectExceptionMessage('non-schema position');
        $selector->rejectNonSchema($this->schema('/paths', []), $this->tempDir . '/api.json');
    }

    #[DataProvider('staleRules')]
    public function testUnusedPoliciesReportEligibleNames(TypeMapping $types, string $reason): void
    {
        $selector = $this->selector($types);
        $selector->select($this->schema('/components/schemas/Value', ['format' => 'uuid', 'x-enabled' => false]), $this->references());
        $selector->enumMode($this->schema('/components/schemas/Status', [], 'current'), $this->references()->registry());
        $selector->discriminator('Pet', 'current');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($reason);
        $this->expectExceptionMessage('Available names:');

        $selector->validate();
    }

    /**
     * Supply unmatched selectors rather than traversing unused schemas.
     */
    public static function staleRules(): iterable
    {
        yield 'schema' => [(new TypeMapping)->schema('Valu', 'string'), 'schema [Valu]'];
        yield 'pointer' => [(new TypeMapping)->pointer('/components/schemas/Typo', 'mixed'), 'pointer [/components/schemas/Typo]'];
        yield 'extension value' => [(new TypeMapping)->extension('x-enabled', true, 'bool'), 'extension [x-enabled] = true'];
        yield 'enum source' => [(new TypeMapping)->enum('Status', EnumMode::Native, 'legacy'), 'enum [Status] for source [legacy]'];
        yield 'enum pointer' => [(new TypeMapping)->enumAt('/wrong', EnumMode::Open), 'enum pointer [/wrong]'];
        yield 'discriminator' => [(new TypeMapping)->discriminator('Animal', 'kind'), 'discriminator [Animal]'];
    }

    /**
     * Freeze a definition into a new generation-owned selector.
     */
    private function selector(TypeMapping $types): TypeSelector
    {
        return new TypeSelector($types->freeze($this->packageLayout('Example\Sdk'), $this->sources));
    }

    /**
     * Resolve each source independently while sharing generation-wide policy tracking.
     */
    private function references(string $source = 'legacy', bool $opaque = false): ReferenceResolver
    {
        $document = ['openapi' => '3.1.2', 'components' => ['schemas' => ['Value' => ['items' => true]]]];

        if ($opaque) {
            $document['jsonSchemaDialect'] = 'https://example.com/custom-schema';
        }

        [$references] = $this->loadReferences($document, OpenApiSource::file('api.json')->key($source));
        $references->entry();

        return $references;
    }

    /**
     * Build a consumed schema position without introducing a source loader.
     */
    private function schema(string $pointer, array $values, string $source = 'legacy', string $file = 'api.json'): SourceTarget
    {
        $location = new SourcePointer($this->tempDir . '/sdk.php', $source, $this->tempDir . '/' . $file, $pointer);

        return new SourceTarget(SourceNode::from((object) $values, $location), new SourceAddress($location->file, $pointer));
    }
}
