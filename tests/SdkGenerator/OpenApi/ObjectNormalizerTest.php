<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Normalization\ObjectNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;
use function json_decode;

class ObjectNormalizerTest extends TestCase
{
    public function testOpenBranchesCombinePropertiesAndRetainIntersectingValueSources(): void
    {
        $first = $this->schema('first', '{"type":"object","properties":{"id":{"type":"integer"}},"required":["id"]}');
        $second = $this->schema('second', '{"type":"object","properties":{"name":{"type":"string"}},"additionalProperties":{"type":"number"}}');
        $shape = (new ObjectNormalizer)->normalize([$first, $second], static fn () => false);

        $this->assertSame(['id', 'name'], array_keys($shape->properties));
        $this->assertSame([$first->properties['id'], $second->additionalProperties], $shape->properties['id']);
        $this->assertSame([$second->properties['name']], $shape->properties['name']);
        $this->assertSame([$second->additionalProperties], $shape->additionalProperties);
        $this->assertSame(['id'], $shape->required);
        $this->assertSame([], $shape->excluded);
        $this->assertSame([], $shape->warnings);
    }

    public function testClosedBranchExcludesAnotherBranchesPropertyWithoutTraversingIt(): void
    {
        $closed = $this->schema('closed', '{"type":"object","properties":{"a":{"type":"string"}},"additionalProperties":false}');
        $extension = $this->schema('extension', '{"type":"object","properties":{"b":{"$ref":"missing.json"}}}');
        $normalizer = new ObjectNormalizer;
        $shape = $normalizer->normalize([$closed, $extension], static fn () => false);
        $reversed = $normalizer->normalize([$extension, $closed], static fn () => false);

        $this->assertSame(['a'], array_keys($shape->properties));
        $this->assertSame(['b'], $shape->excluded);
        $this->assertFalse($shape->additionalProperties);
        $this->assertCount(1, $shape->warnings);
        $this->assertStringContainsString('/extension/properties/b', $shape->warnings[0]);
        $this->assertStringContainsString('/closed/additionalProperties', $shape->warnings[0]);
        $this->assertEquals($shape, $reversed);
        $this->assertSame('missing.json', $extension->properties['b']->node->get('$ref')->value);
    }

    public function testExplicitFalsePropertyExcludesItsNameFromAnOpenBagWithoutWarning(): void
    {
        $schema = $this->schema('object', '{"type":"object","properties":{"secret":false,"value":true}}');
        $shape = (new ObjectNormalizer)->normalize([$schema], static fn () => false);

        $this->assertSame(['value' => [$schema->properties['value']]], $shape->properties);
        $this->assertSame([], $shape->additionalProperties);
        $this->assertSame(['secret'], $shape->excluded);
        $this->assertSame([], $shape->directionExcluded);
        $this->assertSame([], $shape->warnings);
    }

    public function testRequiredAdditionalKeysRemainBagRequirementsRatherThanProperties(): void
    {
        $schema = $this->schema('object', '{"type":"object","required":["id","0"],"additionalProperties":{"type":"string"}}');
        $shape = (new ObjectNormalizer)->normalize([$schema], function (): never {
            $this->fail('A required-only bag key has no property annotation to inspect.');
        });

        $this->assertSame([], $shape->properties);
        $this->assertSame(['0', 'id'], $shape->required);
        $this->assertSame([$schema->additionalProperties], $shape->additionalProperties);
    }

    public function testDirectionalExclusionsRemovePresenceRequirementsAndBagMembership(): void
    {
        $schema = $this->schema('object', '{"type":"object","properties":{"id":{"type":"integer","readOnly":true},"name":{"type":"string"}},"required":["id","name"]}');
        $shape = (new ObjectNormalizer)->normalize([$schema], static fn (array $sources): bool => $sources[0]->node->get('readOnly')?->value === true);

        $this->assertSame(['name'], array_keys($shape->properties));
        $this->assertSame(['name'], $shape->required);
        $this->assertSame(['id'], $shape->excluded);
        $this->assertSame(['id'], $shape->directionExcluded);
        $this->assertSame([], $shape->additionalProperties);
        $this->assertSame([], $shape->warnings);
    }

    #[DataProvider('impossibleObjects')]
    public function testRequiredForbiddenNamesReportRequirementAndRestriction(array $documents, string $restriction): void
    {
        $branches = [];

        foreach ($documents as $name => $document) {
            $branches[] = $this->schema($name, $document);
        }

        try {
            (new ObjectNormalizer)->normalize($branches, static fn () => false);
        } catch (InvalidOpenApiException $exception) {
            $this->assertStringContainsString('/required/0', $exception->getMessage());
            $this->assertStringContainsString($restriction, $exception->getMessage());
            $this->assertStringContainsString('exact type mapping', $exception->getMessage());

            return;
        }

        $this->fail('An impossible required property was accepted.');
    }

    /**
     * Provide direct and cross-branch required-name contradictions.
     */
    public static function impossibleObjects(): iterable
    {
        yield 'false property' => [[
            'object' => '{"type":"object","properties":{"secret":false},"required":["secret"]}',
        ], '/object/properties/secret'];
        yield 'closed additional key' => [[
            'object' => '{"type":"object","required":["id"],"additionalProperties":false}',
        ], '/object/additionalProperties'];
        yield 'closed sibling' => [[
            'closed' => '{"type":"object","properties":{"a":true},"additionalProperties":false}',
            'extension' => '{"type":"object","properties":{"b":true},"required":["b"]}',
        ], '/closed/additionalProperties'];
    }

    public function testRepeatedBranchesDoNotDuplicateConstraintsOrRequiredNames(): void
    {
        $schema = $this->schema('object', '{"type":"object","properties":{"id":{"type":"integer"}},"required":["id"],"additionalProperties":{"type":"string"}}');
        $shape = (new ObjectNormalizer)->normalize([$schema, $schema], static fn () => false);

        $this->assertSame([$schema->properties['id']], $shape->properties['id']);
        $this->assertSame([$schema->additionalProperties], $shape->additionalProperties);
        $this->assertSame(['id'], $shape->required);
    }

    public function testClosedBranchesRecognizeOnlyTheirOwnPropertyDeclarations(): void
    {
        $first = $this->schema('first', '{"type":"object","properties":{"a":true,"b":true},"additionalProperties":false}');
        $second = $this->schema('second', '{"type":"object","properties":{"b":{"type":"string"}},"additionalProperties":false}');
        $shape = (new ObjectNormalizer)->normalize([$first, $second], static fn () => false);

        $this->assertSame(['b' => [$first->properties['b'], $second->properties['b']]], $shape->properties);
        $this->assertSame(['a'], $shape->excluded);
        $this->assertFalse($shape->additionalProperties);
    }

    public function testForbiddenOptionalNamesDoNotInvokeTheAnnotationLookup(): void
    {
        $closed = $this->schema('closed', '{"type":"object","additionalProperties":false}');
        $extension = $this->schema('extension', '{"type":"object","properties":{"unused":{"$ref":"missing.json"}}}');
        $shape = (new ObjectNormalizer)->normalize([$closed, $extension], function (): never {
            $this->fail('A forbidden optional property must not load its referenced value.');
        });

        $this->assertSame(['unused'], $shape->excluded);
        $this->assertSame([], $shape->properties);
    }

    public function testExplicitTrueBagRemainsAValueTargetOnlyOutsideItsOwnDeclaredProperties(): void
    {
        $first = $this->schema('first', '{"properties":{"a":true},"additionalProperties":true}');
        $second = $this->schema('second', '{"properties":{"b":true}}');
        $shape = (new ObjectNormalizer)->normalize([$first, $second], static fn () => false);

        $this->assertSame([$first->properties['a']], $shape->properties['a']);
        $this->assertSame([$first->additionalProperties, $second->properties['b']], $shape->properties['b']);
        $this->assertSame([$first->additionalProperties], $shape->additionalProperties);
    }

    public function testDirectionalExclusionPrecedesRequiredForbiddenFailure(): void
    {
        $closed = $this->schema('closed', '{"type":"object","additionalProperties":false}');
        $extension = $this->schema('extension', '{"type":"object","properties":{"id":{"readOnly":true}},"required":["id"]}');
        $seen = [];
        $shape = (new ObjectNormalizer)->normalize([$closed, $extension], function (array $sources) use (&$seen): bool {
            $seen = $sources;

            return true;
        });

        $this->assertSame([$extension->properties['id']], $seen);
        $this->assertSame(['id'], $shape->excluded);
        $this->assertSame(['id'], $shape->directionExcluded);
        $this->assertSame([], $shape->required);
        $this->assertSame([], $shape->properties);
        $this->assertSame([], $shape->warnings);
    }

    /**
     * Parse a local branch while keeping its property and additional-value targets.
     */
    private function schema(string $name, string $json): Schema
    {
        $location = new SourcePointer('/sdk.php', 'service', '/api.json', '/' . $name);
        $target = new SourceTarget(
            SourceNode::from(json_decode($json, flags: JSON_THROW_ON_ERROR), $location),
            new SourceAddress('/api.json', $location->pointer),
        );

        return (new SchemaNormalizer)->normalize($target, OpenApiVersion::OpenApi31);
    }
}
