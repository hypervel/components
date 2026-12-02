<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Rendering;

use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\SchemaNameResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\Rendering\SchemaDocumentation;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SchemaDocumentationTest extends TestCase
{
    public function testReferenceOccurrencesDoNotChangeOrRepeatClassDocumentation(): void
    {
        $properties = [
            'owner' => ['$ref' => '#/components/schemas/Pet', 'description' => '<b>Owner</b> pet.', 'deprecated' => true],
            'backup' => ['$ref' => '#/components/schemas/Pet', 'description' => 'Backup pet.'],
            'other' => ['$ref' => '#/components/schemas/Pet'],
        ];
        $nodes = $this->compile($properties, [
            'Pet' => ['type' => 'object', 'description' => 'A pet.', 'properties' => ['name' => ['type' => 'string']]],
        ]);

        foreach ($nodes as [$node, $primary]) {
            $declaration = SchemaDocumentation::declaration($node, $primary);
            $this->assertSame('A pet.', $declaration->description);
            $this->assertFalse($declaration->deprecated);
        }

        $owner = SchemaDocumentation::occurrence(...[...$nodes['owner'], true]);
        $backup = SchemaDocumentation::occurrence(...[...$nodes['backup'], true]);
        $other = SchemaDocumentation::occurrence(...[...$nodes['other'], true]);
        $this->assertSame('Owner pet.', $owner->description);
        $this->assertTrue($owner->deprecated);
        $this->assertSame('Backup pet.', $backup->description);
        $this->assertFalse($backup->deprecated);
        $this->assertNull($other->description);
    }

    public function testScalarReferencesInheritAnnotationsWhenNoDeclarationCarriesThem(): void
    {
        $nodes = $this->compile([
            'id' => ['$ref' => '#/components/schemas/Identifier'],
            'other' => ['$ref' => '#/components/schemas/Identifier', 'description' => 'Other identifier.'],
        ], ['Identifier' => ['type' => 'string', 'description' => 'Provider identifier.', 'deprecated' => true]]);
        $inherited = SchemaDocumentation::occurrence(...[...$nodes['id'], false]);
        $local = SchemaDocumentation::occurrence(...[...$nodes['other'], false]);

        $this->assertSame('Provider identifier.', $inherited->description);
        $this->assertTrue($inherited->deprecated);
        $this->assertSame('Other identifier.', $local->description);
        $this->assertTrue($local->deprecated);
    }

    public function testNullableAliasesRetainLocalAnnotationsWithoutChangingTheirMemberDeclaration(): void
    {
        $nodes = $this->compile([
            'droplet' => [
                'description' => 'Requires `droplet:read` scope.', 'deprecated' => true,
                'anyOf' => [['$ref' => '#/components/schemas/Droplet'], ['type' => 'null']],
            ],
        ], ['Droplet' => [
            'type' => 'object', 'description' => 'A Droplet.',
            'properties' => ['id' => ['type' => 'integer']], 'required' => ['id'],
        ]]);
        [$node, $primary] = $nodes['droplet'];
        $declaration = SchemaDocumentation::declaration($node, $primary);
        $occurrence = SchemaDocumentation::occurrence($node, $primary, true);

        $this->assertSame('A Droplet.', $declaration->description);
        $this->assertFalse($declaration->deprecated);
        $this->assertSame('Requires `droplet:read` scope.', $occurrence->description);
        $this->assertTrue($occurrence->deprecated);
    }

    public function testLocalCompositionAnnotationsRemainAtTheOccurrenceWithoutFollowingReferences(): void
    {
        $nodes = $this->compile([
            'cors' => ['allOf' => [
                ['$ref' => '#/components/schemas/Policy'],
                ['allOf' => [['description' => 'Use the route policy instead.'], ['deprecated' => true]]],
            ]],
            'other' => ['$ref' => '#/components/schemas/Policy'],
        ], ['Policy' => [
            'type' => 'object', 'description' => 'CORS policy.',
            'properties' => ['origin' => ['type' => 'string']],
        ]], '3.0.3');
        // Nested composition is not an annotation-only naming sibling.
        [$node] = $nodes['cors'];
        $primary = $nodes['other'][1];
        $local = SchemaDocumentation::occurrence($node, $primary, true);

        $this->assertSame('Use the route policy instead.', $local->description);
        $this->assertTrue($local->deprecated);
        $this->assertSame('CORS policy.', SchemaDocumentation::declaration($node, $primary)->description);
        $this->assertNull(SchemaDocumentation::occurrence(...[...$nodes['other'], true])->description);
        $this->assertFalse(SchemaDocumentation::occurrence(...[...$nodes['other'], true])->deprecated);
    }

    #[DataProvider('legacyVersions')]
    public function testLegacyReferenceSiblingsRemainIgnored(string $version, string $reference): void
    {
        $nodes = $this->compile([
            'id' => ['$ref' => $reference, 'description' => 'Ignored.', 'deprecated' => true],
        ], ['Identifier' => ['type' => 'string', 'description' => 'Actual identifier.']], $version);
        $documentation = SchemaDocumentation::occurrence(...[...$nodes['id'], false]);

        $this->assertSame('Actual identifier.', $documentation->description);
        $this->assertFalse($documentation->deprecated);
    }

    /**
     * Cover both dialects whose schema references replace their siblings.
     */
    public static function legacyVersions(): iterable
    {
        yield ['2.0', '#/definitions/Identifier'];
        yield ['3.0.3', '#/components/schemas/Identifier'];
    }

    public function testInlineObjectDocumentationIsEmittedOnlyOnItsDeclaration(): void
    {
        $nodes = $this->compile(['value' => [
            'type' => 'object', 'description' => 'Inline value.', 'deprecated' => true,
            'properties' => ['id' => ['type' => 'integer']],
        ]]);
        [$node, $primary] = $nodes['value'];
        $declaration = SchemaDocumentation::declaration($node, $primary);
        $occurrence = SchemaDocumentation::occurrence($node, $primary, true);

        $this->assertSame('Inline value.', $declaration->description);
        $this->assertTrue($declaration->deprecated);
        $this->assertNull($occurrence->description);
        $this->assertFalse($occurrence->deprecated);
    }

    public function testInlineEnumAnnotationsStayOnTheirFieldWhileNamedEnumsKeepTheirDeclaration(): void
    {
        $nodes = $this->compile([
            'inline' => ['type' => 'string', 'enum' => ['ready'], 'description' => 'Use only with a label.', 'deprecated' => true],
            'named' => ['$ref' => '#/components/schemas/Status'],
        ], ['Status' => ['type' => 'string', 'enum' => ['ready'], 'description' => 'Provider status.', 'deprecated' => true]]);

        $inline = SchemaDocumentation::occurrence(...[...$nodes['inline'], true]);
        $this->assertSame('Use only with a label.', $inline->description);
        $this->assertTrue($inline->deprecated);
        $this->assertEquals(new SchemaDocumentation, SchemaDocumentation::declaration(...$nodes['inline']));

        $named = SchemaDocumentation::declaration(...$nodes['named']);
        $this->assertSame('Provider status.', $named->description);
        $this->assertTrue($named->deprecated);
        $this->assertEquals(new SchemaDocumentation, SchemaDocumentation::occurrence(...[...$nodes['named'], true]));
    }

    public function testPresenceGroupsDescribeLiteralWireNamesOnlyAtTheirDeclaration(): void
    {
        $nodes = $this->compile(['value' => [
            'type' => 'object',
            'properties' => ['literal.name' => ['type' => 'string'], '<name>' => ['type' => 'string']],
            'anyOf' => [['required' => ['literal.name']], ['required' => ['<name>']]],
        ]]);
        [$node, $primary] = $nodes['value'];
        $declaration = SchemaDocumentation::declaration($node, $primary);

        $this->assertSame('The source requires at least one of these field groups: [&quot;\u003Cname\u003E&quot;] or [&quot;literal.name&quot;].', $declaration->presence);
        $this->assertNull(SchemaDocumentation::occurrence($node, $primary, true)->presence);
        $this->assertSame($declaration->presence, SchemaDocumentation::occurrence($node, $primary, false)->presence);
    }

    /**
     * Resolve real property uses so ignored reference siblings stay outside metadata selection.
     *
     * @return array<string, array{SchemaNode, SourceTarget}>
     */
    private function compile(array $properties, array $schemas = [], string $version = '3.1.0'): array
    {
        $layout = $this->packageLayout();
        $schema = ['type' => 'object', 'properties' => $properties];
        $response = $version === '2.0'
            ? ['description' => 'Result', 'schema' => $schema]
            : ['description' => 'Result', 'content' => ['application/json' => ['schema' => $schema]]];
        $document = [
            $version === '2.0' ? 'swagger' : 'openapi' => $version,
            'info' => ['title' => 'Documentation', 'version' => '1'],
            'paths' => ['/value' => ['get' => ['operationId' => 'getValue', 'responses' => ['200' => $response]]]],
        ];

        if ($version === '2.0') {
            $document['produces'] = ['application/json'];
            $document['definitions'] = (object) $schemas;
        } else {
            $document['components'] = ['schemas' => (object) $schemas];
        }

        $this->writeDocument('api.json', $document);
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($configuration, new TypeSelector($configuration->types));
        $api = $model->sources['default'];
        $root = $api->operations[0]->responses->branches[0]->value->path->schema;
        $object = $api->schemas[$root->key()]->object;
        $names = new SchemaNameResolver(new NameResolver($configuration->naming));
        $nodes = [];

        foreach ($object->properties as $name => $sources) {
            $use = SchemaUse::fromConstraints($sources, $root->direction);
            $node = $api->schemas[$use->key()];
            $nodes[$name] = [$node, $names->primary($node, $api->registry)];
        }

        return $nodes;
    }
}
