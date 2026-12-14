<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use DateTimeImmutable;
use Hypervel\SdkGenerator\Definition\ExternalMethod;
use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Definition\TypeRule;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\ExternalCompositionResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\Model\DiscriminatorRequirement;
use Hypervel\SdkGenerator\OpenApi\Normalization\SchemaNormalizer;
use Hypervel\SdkGenerator\OpenApi\OpenApiVersion;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaAncestry;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

use function json_decode;

class ExternalCompositionResolverTest extends TestCase
{
    use VerifiesDoubles;

    public function testNormalizedDefaultsAndAnnotationsPreserveTheMemberMapping(): void
    {
        $root = $this->source('Extended', '{"type":"object","properties":{},"required":[],"additionalProperties":true,"items":true,"title":"Extended","description":"Documentation","default":{},"const":{},"minProperties":1,"readOnly":true,"$id":"https://example.com/extended","allOf":[{"$ref":"#/Base"}]}');
        $schema = (new SchemaNormalizer)->normalize($root, OpenApiVersion::OpenApi31);
        $mapping = $this->mapping();
        $member = ['source' => $this->source('Base'), 'rule' => new TypeRule('schema', 'Base', $mapping)];

        $this->assertSame($mapping, $this->resolver()->resolve($root, [$schema], [$member, $member]));
    }

    #[DataProvider('conversionChanges')]
    public function testEnclosingChangesCannotBeDelegatedToAMemberAdapter(string $json, string $field): void
    {
        $root = $this->source('Extended', $json);
        $schema = (new SchemaNormalizer)->normalize($root, OpenApiVersion::OpenApi31);
        $member = ['source' => $this->source('Base'), 'rule' => new TypeRule('schema', 'Base', $this->mapping())];

        try {
            $this->resolver()->resolve($root, [$schema], [$member]);
        } catch (InvalidDefinitionException $exception) {
            $this->assertStringContainsString('schema [Base]', $exception->getMessage());
            $this->assertStringContainsString('/Base', $exception->getMessage());
            $this->assertStringContainsString('/Extended', $exception->getMessage());
            $this->assertStringContainsString("[{$field}]", $exception->getMessage());
            $this->assertStringContainsString('exact mapping on the enclosing schema', $exception->getMessage());

            return;
        }

        $this->fail('An enclosing conversion change was accepted.');
    }

    /**
     * Cover every normalized field that changes conversion beyond the mapped member.
     */
    public static function conversionChanges(): iterable
    {
        yield 'impossible value' => ['false', 'false schema'];
        yield 'properties' => ['{"properties":{"label":{"type":"string"}}}', 'properties'];
        yield 'required bag key' => ['{"required":["label"]}', 'required'];
        yield 'closed object' => ['{"additionalProperties":false}', 'additionalProperties'];
        yield 'typed bag' => ['{"additionalProperties":{"type":"string"}}', 'additionalProperties'];
        yield 'array items' => ['{"items":{"type":"string"}}', 'items'];
        yield 'tuple' => ['{"prefixItems":[{"type":"string"}]}', 'prefixItems'];
        yield 'anyOf' => ['{"anyOf":[{"type":"string"}]}', 'anyOf'];
        yield 'oneOf' => ['{"oneOf":[{"type":"string"}]}', 'oneOf'];
        yield 'structural keyword' => ['{"unevaluatedProperties":false}', 'unevaluatedProperties'];
        yield 'enum' => ['{"enum":["value"]}', 'enum'];
        yield 'extensible enum' => ['{"x-extensible-enum":["value"]}', 'x-extensible-enum'];
        yield 'format' => ['{"format":"date"}', 'format'];
        yield 'discriminator' => ['{"discriminator":{"propertyName":"kind"}}', 'discriminator'];
        yield 'modern reference sibling' => ['{"$ref":"#/Base","properties":{"label":{"type":"string"}}}', 'properties'];
    }

    public function testIgnoredLegacyReferenceSiblingsDoNotChangeConversion(): void
    {
        $root = $this->source('Extended', '{"$ref":"#/Base","properties":{"label":{"type":"string"}}}');
        $schema = (new SchemaNormalizer)->normalize($root, OpenApiVersion::OpenApi30);
        $mapping = $this->mapping();
        $member = ['source' => $this->source('Base'), 'rule' => new TypeRule('schema', 'Base', $mapping)];

        $this->assertSame($mapping, $this->resolver()->resolve($root, [$schema], [$member]));
    }

    #[DataProvider('secondMappings')]
    public function testDistinctMappedTargetsCannotBeCombined(bool $external): void
    {
        $mapping = $this->mapping();
        $mapped = [
            ['source' => $this->source('Base'), 'rule' => new TypeRule('schema', 'Base', $mapping)],
            ['source' => $this->source('Other'), 'rule' => new TypeRule('schema', 'Other', $external ? $mapping : 'mixed')],
        ];

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('multiple mapped targets');

        $this->resolver()->resolve($this->source('Extended'), [], $mapped);
    }

    /**
     * Include an identical adapter and a native rule on a different schema.
     */
    public static function secondMappings(): iterable
    {
        yield 'same adapter' => [true];
        yield 'native mapping' => [false];
    }

    public function testNativeOnlyCompositionRemainsOwnedByOrdinaryTypeReduction(): void
    {
        $root = $this->source('Extended', '{"properties":{"label":{"type":"string"}}}');
        $schema = (new SchemaNormalizer)->normalize($root, OpenApiVersion::OpenApi31);
        $member = ['source' => $this->source('Base'), 'rule' => new TypeRule('schema', 'Base', 'mixed')];

        $this->assertNull($this->resolver()->resolve($root, [$schema], [$member]));
    }

    public function testAConsumedDiscriminatorAllowsOnlyItsOwningTagContract(): void
    {
        $root = $this->source('Union', '{"type":"object","properties":{"kind":{"type":"string"}},"required":["kind"],"oneOf":[{"$ref":"#/Base"}],"discriminator":{"propertyName":"kind"}}');
        $schema = (new SchemaNormalizer)->normalize($root, OpenApiVersion::OpenApi31);
        $mapping = $this->mapping();
        $member = ['source' => $this->source('Base'), 'rule' => new TypeRule('schema', 'Base', $mapping)];
        $requirement = new DiscriminatorRequirement('kind', ['base'], $root, 'oneOf');

        $this->assertSame($mapping, $this->resolver()->resolve($root, [$schema], [$member], [$requirement]));
    }

    #[DataProvider('discriminatorAdditions')]
    public function testTagRequirementsDoNotExemptOtherConversionFacts(string $json, string $pointer, bool $otherOwner): void
    {
        $root = $this->source('Union', $json);
        $schema = (new SchemaNormalizer)->normalize($root, OpenApiVersion::OpenApi31);
        $member = ['source' => $this->source('Base'), 'rule' => new TypeRule('schema', 'Base', $this->mapping())];
        $requirement = new DiscriminatorRequirement('kind', ['base'], $otherOwner ? $this->source('Other') : $root, 'oneOf');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($pointer);
        $this->resolver()->resolve($root, [$schema], [$member], [$requirement]);
    }

    /**
     * Keep the exemption local to the declared tag and consumed group.
     */
    public static function discriminatorAdditions(): iterable
    {
        yield 'other property' => ['{"properties":{"kind":{"type":"string"},"trace":{"type":"string"}}}', '/Union/properties/trace', false];
        yield 'other requirement' => ['{"required":["kind","trace"]}', '/Union/required/1', false];
        yield 'unresolved group' => ['{"oneOf":[{"$ref":"#/Base"}],"anyOf":[{"type":"object"}]}', '/Union/anyOf', false];
        yield 'closed object' => ['{"additionalProperties":false}', '/Union/additionalProperties', false];
        yield 'other owner' => ['{"properties":{"kind":{"type":"string"}}}', '/Union/properties/kind', true];
    }

    /**
     * Keep local conversion tests independent of reference traversal.
     */
    private function resolver(): ExternalCompositionResolver
    {
        $ancestry = Double::for(SchemaAncestry::class)->strict();
        $ancestry->allows('conjunction')->resolves(static fn (SourceTarget $source): array => [$source->address->key() => $source]);
        $policies = Double::for(TypeSelector::class)->passthru();
        $policies->allows('hasMapping')->returns(false);

        return new ExternalCompositionResolver($ancestry, $policies, Double::for(ReferenceResolver::class)->strict());
    }

    /**
     * Describe native callable contracts without executing conversion.
     */
    private function mapping(): ExternalTypeMapping
    {
        return new ExternalTypeMapping(
            DateTimeImmutable::class,
            ExternalMethod::resolve(DateTimeImmutable::class, 'createFromTimestamp', true, 1, '/sdk.php'),
            ExternalMethod::resolve(DateTimeImmutable::class, 'getTimestamp', false, 0, '/sdk.php'),
            false,
            [],
        );
    }

    /**
     * Create a real source target for local schema normalization.
     */
    private function source(string $name, string $json = '{}'): SourceTarget
    {
        $location = new SourcePointer('/sdk.php', 'service', '/api.json', '/' . $name);

        return new SourceTarget(
            SourceNode::from(json_decode($json, flags: JSON_THROW_ON_ERROR), $location),
            new SourceAddress('/api.json', $location->pointer),
        );
    }
}
