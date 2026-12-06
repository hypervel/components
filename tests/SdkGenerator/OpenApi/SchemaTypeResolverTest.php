<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SchemaTypeResolver;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_unique;
use function array_values;
use function count;
use function substr;

class SchemaTypeResolverTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('compositionKinds')]
    public function testSharedDependenciesAreDescribedOnce(string $kind): void
    {
        $source = $this->source('Leaf');
        $nodes = ['Leaf' => new Schema($source, types: ['string'])];

        for ($index = 0; $index < 20; ++$index) {
            $parent = $this->source('Layer' . $index);
            $nodes['Layer' . $index] = new Schema($parent, composition: [$kind => [$source, $source]]);
            $source = $parent;
        }

        $calls = [];
        $resolved = (new SchemaTypeResolver(Double::for(ReferenceResolver::class)->strict()))->resolve($source, false, function (SourceTarget $target) use ($nodes, &$calls): Schema {
            $name = substr($target->address->pointer, 1);
            $calls[$name] = ($calls[$name] ?? 0) + 1;

            return $nodes[$name];
        }, []);

        $this->assertCount(count($nodes), $calls);
        $this->assertSame([1], array_values(array_unique($calls)));
        $this->assertSame(['string'], $resolved[SchemaTypeResolver::key($source, false)]);
    }

    /**
     * Cover repeated conjunction and alternative dependencies.
     */
    public static function compositionKinds(): iterable
    {
        yield 'allOf' => ['allOf'];
        yield 'anyOf' => ['anyOf'];
        yield 'oneOf' => ['oneOf'];
    }

    public function testRecursiveKindsAreCompleteForEveryNodeAndEntryPoint(): void
    {
        $object = $this->source('Object');
        $choice = $this->source('Choice');
        $string = $this->source('String');
        $nodes = [
            '/Object' => new Schema($object, types: ['object'], composition: ['allOf' => [$choice]]),
            '/Choice' => new Schema($choice, composition: ['anyOf' => [$object, $string]]),
            '/String' => new Schema($string, types: ['string']),
        ];
        $describe = static fn (SourceTarget $source): Schema => $nodes[$source->address->pointer];
        $resolver = new SchemaTypeResolver(Double::for(ReferenceResolver::class)->strict());
        $fromObject = $resolver->resolve($object, false, $describe, []);
        $fromChoice = $resolver->resolve($choice, false, $describe, []);

        $this->assertSame(['object'], $fromObject[SchemaTypeResolver::key($object, false)]);
        $this->assertSame(['object', 'string'], $fromObject[SchemaTypeResolver::key($choice, false)]);
        $this->assertEquals($fromObject, $fromChoice);
    }

    public function testBackwardRestrictionsPropagateThroughACycleWithForwardNeutralEdges(): void
    {
        $nodes = [];
        $any = $this->source('Any');
        $nodes['/Any'] = new Schema($any);

        for ($index = 0; $index < 128; ++$index) {
            $source = $this->source('Schema' . $index);
            $allOf = [];

            if ($index < 127) {
                $union = $this->source('Union' . $index);
                $nodes[$union->address->pointer] = new Schema($union, composition: ['anyOf' => [$this->source('Schema' . ($index + 1)), $any]]);
                $allOf[] = $union;
            }

            if ($index > 0) {
                $allOf[] = $this->source('Schema' . ($index - 1));
            }

            $nodes[$source->address->pointer] = new Schema($source, types: $index === 0 ? ['string'] : null, composition: ['allOf' => $allOf]);
        }

        $calls = 0;
        $resolved = (new SchemaTypeResolver(Double::for(ReferenceResolver::class)->strict()))->resolve($this->source('Schema0'), false, function (SourceTarget $target) use ($nodes, &$calls): Schema {
            ++$calls;

            return $nodes[$target->address->pointer];
        }, []);

        $this->assertSame(count($nodes), $calls);

        for ($index = 0; $index < 128; ++$index) {
            $this->assertSame(['string'], $resolved[SchemaTypeResolver::key($this->source('Schema' . $index), false)]);
        }
    }

    public function testCompletedUnknownValuesAreCacheHitsAndMappingsAreTerminalKinds(): void
    {
        $known = $this->source('Known');
        $root = $this->source('Root');
        $cached = [SchemaTypeResolver::key($known, false) => null];
        $resolver = new SchemaTypeResolver(Double::for(ReferenceResolver::class)->strict());
        $values = $resolver->resolve($root, false, function (SourceTarget $target) use ($root, $known): Schema {
            $this->assertSame($root, $target);

            return new Schema($root, composition: ['allOf' => [$known]], types: ['integer']);
        }, $cached);

        $this->assertSame(['integer'], $values[SchemaTypeResolver::key($root, false)]);
        $this->assertArrayNotHasKey(SchemaTypeResolver::key($known, false), $values);
        $this->assertSame([], $resolver->resolve($known, false, function (): never {
            $this->fail('A completed unconstrained kind set was recomputed.');
        }, $cached));
        $this->assertSame(
            [SchemaTypeResolver::key($root, false) => ['integer', 'string']],
            $resolver->resolve($root, false, static fn (): array => ['string', 'integer'], []),
        );
    }

    /**
     * Give each normalized schema a stable source address.
     */
    private function source(string $name): SourceTarget
    {
        $location = new SourcePointer('/sdk.php', 'service', '/api.json', '/' . $name);

        return new SourceTarget(SourceNode::from((object) [], $location), new SourceAddress('/api.json', $location->pointer));
    }
}
