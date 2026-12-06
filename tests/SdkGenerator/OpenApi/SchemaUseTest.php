<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use DateTimeImmutable;
use Hypervel\SdkGenerator\Definition\ExternalMethod;
use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;

use function array_map;
use function array_unique;
use function count;

class SchemaUseTest extends TestCase
{
    public function testDirectionVocabularyAndLocalOverridesCannotShareGraphEntries(): void
    {
        $source = $this->source();
        $uses = [
            new SchemaUse($source, SchemaDirection::Input),
            new SchemaUse($source, SchemaDirection::Output),
            new SchemaUse($source, SchemaDirection::Output, inline: true),
            new SchemaUse($source, SchemaDirection::Output, type: 'mixed'),
            new SchemaUse($source, SchemaDirection::Output, type: 'string'),
            new SchemaUse($source, SchemaDirection::Output, kinds: ['string']),
        ];
        $keys = array_map(static fn (SchemaUse $use): string => $use->key(), $uses);

        $this->assertCount(count($uses), array_unique($keys));
        $this->assertSame($keys[0], (new SchemaUse($source, SchemaDirection::Input))->key());
    }

    public function testCurrentAddressAndConfiguredSourceBothContributeToIdentity(): void
    {
        $source = $this->source();
        $moved = new SourceTarget($source->node, new SourceAddress('/api.json', '/components/schemas/Moved'));
        $original = new SchemaUse($source, SchemaDirection::Output);

        $this->assertNotSame($original->key(), (new SchemaUse($moved, SchemaDirection::Output))->key());
        $this->assertNotSame($original->key(), (new SchemaUse($this->source('other'), SchemaDirection::Output))->key());
    }

    public function testEquivalentDecoderKindSetsShareIdentity(): void
    {
        $source = $this->source();
        $first = new SchemaUse($source, SchemaDirection::Output, kinds: ['string', 'number', 'integer', 'string']);
        $second = new SchemaUse($source, SchemaDirection::Output, kinds: ['number', 'string']);

        $this->assertSame($first->key(), $second->key());
        $this->assertSame(['number', 'string'], $first->kinds);
        $this->assertNull(SchemaUse::fromConstraints([$source], SchemaDirection::Output)->kinds);
    }

    public function testExternalIdentityUsesCallableContractsRatherThanReflectionObjectIdentity(): void
    {
        $source = $this->source();
        $first = new SchemaUse($source, SchemaDirection::Output, type: $this->mapping('getTimestamp'));
        $same = new SchemaUse($source, SchemaDirection::Output, type: $this->mapping('getTimestamp'));
        $different = new SchemaUse($source, SchemaDirection::Output, type: $this->mapping('getOffset'));

        $this->assertSame($first->key(), $same->key());
        $this->assertNotSame($first->key(), $different->key());
    }

    public function testIntersectionsRetainStableIdentityWithoutDuplicateTargets(): void
    {
        $source = $this->source();
        $first = new SourceTarget($source->node, new SourceAddress('/api.json', '/constraints/first'));
        $second = new SourceTarget($source->node, new SourceAddress('/api.json', '/constraints/second'));
        $plain = new SchemaUse($source, SchemaDirection::Input);
        $intersection = new SchemaUse($source, SchemaDirection::Input, constraints: [$second, $first, $first, $source]);
        $reordered = new SchemaUse($source, SchemaDirection::Input, constraints: [$first, $second]);

        $this->assertSame($intersection->key(), $reordered->key());
        $this->assertSame($intersection->constraints, $reordered->constraints);
        $this->assertCount(2, $intersection->constraints);
        $this->assertNotSame($plain->key(), $intersection->key());
        $this->assertSame($plain->key(), (new SchemaUse($source, SchemaDirection::Input, constraints: [$source]))->key());
        $this->assertNotSame($intersection->key(), (new SchemaUse($source, SchemaDirection::Output, constraints: [$first, $second]))->key());
    }

    /**
     * Describe native callable contracts without invoking date conversion.
     */
    private function mapping(string $serializer): ExternalTypeMapping
    {
        return new ExternalTypeMapping(
            DateTimeImmutable::class,
            ExternalMethod::resolve(DateTimeImmutable::class, 'createFromTimestamp', true, 1, '/sdk.php'),
            ExternalMethod::resolve(DateTimeImmutable::class, $serializer, false, 0, '/sdk.php'),
            false,
            [],
        );
    }

    /**
     * Retain source provenance separately from the current graph address.
     */
    private function source(string $key = 'service'): SourceTarget
    {
        $location = new SourcePointer('/sdk.php', $key, '/api.json', '/components/schemas/Value');

        return new SourceTarget(SourceNode::from((object) ['type' => 'string'], $location), new SourceAddress('/api.json', $location->pointer));
    }
}
