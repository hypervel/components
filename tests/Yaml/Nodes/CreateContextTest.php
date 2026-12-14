<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use DateTime;
use DateTimeImmutable;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\CreateContext;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\OrderedMap;
use Hypervel\Yaml\Nodes\Pairs;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\StringTag;
use InvalidArgumentException;
use JsonSerializable;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function array_map;
use function count;
use function iterator_to_array;

class CreateContextTest extends TestCase
{
    public function testNativeValuesSelectTypedNodesWithoutConflatingEmptyMapsAndLists(): void
    {
        $schema = Schema::core();
        $large = BigInteger::fromString('18446744073709551615');
        $node = (new CreateContext($schema))->build([
            'name' => 'Build', 'enabled' => true, 'empty' => null,
            'count' => 2, 'ratio' => 2.0, 'large' => $large, 'list' => [], 'map' => new stdClass,
        ]);

        $this->assertInstanceOf(Mapping::class, $node);

        foreach (['name' => 'Build', 'enabled' => true, 'empty' => null, 'count' => 2, 'ratio' => 2.0, 'large' => $large] as $key => $value) {
            $this->assertSame($value, $node->get($key)->value);
            $this->assertSame($schema, $node->get($key)->schema);
        }

        $this->assertInstanceOf(Sequence::class, $node->get('list'));
        $this->assertInstanceOf(Mapping::class, $node->get('map'));
    }

    public function testExplicitTagsUseValidationAndPreserveTheSelectedMeaning(): void
    {
        $node = (new CreateContext(Schema::core(), new CreateOptions(tag: '!!binary')))->build("\0bytes");

        $this->assertSame("\0bytes", $node->value);
        $this->assertSame('tag:yaml.org,2002:binary', $node->tag);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not accept string');

        (new CreateContext(Schema::core(), new CreateOptions(tag: '!!int')))->build('123');
    }

    public function testKnownTimestampCreationSnapshotsDatesWithoutEnablingImplicitTimestampParsing(): void
    {
        $schema = Schema::core();
        $date = new DateTime('2026-09-13T12:34:56+02:00');
        $serialized = new SerializedCreationValue($date);
        $node = (new CreateContext($schema))->build([$date, $serialized]);
        $date->modify('+1 day');

        foreach ($node as $scalar) {
            $this->assertInstanceOf(DateTimeImmutable::class, $scalar->value);
            $this->assertSame('2026-09-13T12:34:56+02:00', $scalar->value->format('c'));
            $this->assertSame('tag:yaml.org,2002:timestamp', $scalar->definition->name());
        }

        $this->assertNull($schema->matchScalar('2026-09-13'));
    }

    public function testEnumFallbackDoesNotCreateAliasesAndCustomTagsTakePrecedence(): void
    {
        $node = (new CreateContext(Schema::core()))->build([CreationState::Ready, CreationState::Ready, CreationMode::Automatic]);

        $this->assertSame(['ready', 'ready', 'Automatic'], array_map(fn (Scalar $value) => $value->value, iterator_to_array($node)));
        $this->assertNull($node->get(0)->anchor);
        $schema = Schema::core()->withTags([new CreationStateTag]);
        $custom = (new CreateContext($schema))->build(CreationState::Ready);

        $this->assertSame(CreationState::Ready, $custom->value);
        $this->assertSame('!state', $custom->definition->name());
    }

    public function testTraversalEnumsRemainOrdinaryInputWithoutAReplacer(): void
    {
        $schema = Schema::core();
        $node = (new CreateContext($schema))->build([VisitAction::Remove, VisitAction::Skip]);

        $this->assertSame('Remove', $node->get(0)->value);
        $this->assertSame('Skip', $node->get(1)->value);
        $this->assertSame('Remove', (new CreateContext($schema))->build(VisitAction::Remove)->value);
        $this->assertNull((new CreateContext($schema, new CreateOptions(replacer: fn () => VisitAction::Remove)))->build('value')->value);
    }

    public function testIteratorsAreConsumedOnceAndRepeatedObjectsReceiveAliases(): void
    {
        $reads = 0;
        $iterator = (function () use (&$reads) {
            ++$reads;
            yield 'ignored' => 'first';
            yield 'also-ignored' => 'second';
        })();
        $node = (new CreateContext(Schema::core()))->build([$iterator, $iterator]);

        $this->assertSame(1, $reads);
        $this->assertSame('first', $node->get(0)->get(0)->value);
        $this->assertSame('second', $node->get(0)->get(1)->value);
        $this->assertInstanceOf(Alias::class, $node->get(1));
        $this->assertSame($node->get(0)->anchor, $node->get(1)->name);
    }

    public function testGeneratedAnchorsReserveExplicitNodesLaterInTheInputAndTheExistingRoot(): void
    {
        $schema = Schema::core();
        $existing = new Scalar('existing', $schema->string(), $schema);
        $existing->anchor = 'a1';
        $explicit = new Scalar('explicit', $schema->string(), $schema);
        $explicit->anchor = 'a2';
        $shared = (object) ['actual' => 'shared'];
        $node = (new CreateContext($schema, root: $existing))->build([$shared, $shared, $explicit, $shared]);

        $this->assertSame('a3', $node->get(0)->anchor);
        $this->assertSame('a3', $node->get(1)->name);
        $this->assertSame($explicit, $node->get(2));
        $this->assertSame('a3', $node->get(3)->name);
    }

    public function testRecursiveObjectsUseAliasesAndDisablingAliasesStillRejectsCycles(): void
    {
        $value = new stdClass;
        $value->self = $value;
        $node = (new CreateContext(Schema::core()))->build($value);

        $this->assertSame('a1', $node->anchor);
        $this->assertSame('a1', $node->get('self')->name);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Recursive objects');

        (new CreateContext(Schema::core(), new CreateOptions(aliasDuplicateObjects: false)))->build($value);
    }

    public function testSerializedWrappersRespectDepthWithoutConsumingExtraNodes(): void
    {
        $value = new SerializedCreationValue(new SerializedCreationValue('leaf'));
        $options = new CreateOptions(maxDepth: 2, maxNodes: 1);
        $this->assertSame('leaf', (new CreateContext(Schema::core(), $options))->build($value)->value);

        $this->expectException(DepthLimitException::class);
        (new CreateContext(Schema::core(), $options))->build(new SerializedCreationValue($value));
    }

    public function testDisablingAliasesDuplicatesAcyclicObjects(): void
    {
        $value = (object) ['name' => 'shared'];
        $node = (new CreateContext(Schema::core(), new CreateOptions(aliasDuplicateObjects: false)))->build([$value, $value]);

        $this->assertNotSame($node->get(0), $node->get(1));
        $this->assertSame('shared', $node->get(1)->get('name')->value);
        $this->assertNull($node->get(0)->anchor);
        $this->assertNull($node->get(1)->anchor);
    }

    #[DataProvider('arrayReplacements')]
    public function testReplacersCanCutRecursiveArrayInputBeforeWrappingIt(mixed $replacement): void
    {
        $array = [];
        $array['self'] = &$array;
        $paths = [];
        $options = new CreateOptions(replacer: function ($key, $value, $path) use (&$paths, $replacement) {
            $paths[] = $path;

            return count($path) === 2 ? $replacement : $value;
        });
        $node = (new CreateContext(Schema::core(), $options))->build($array);

        $this->assertSame([[], ['self'], ['self', 'self']], $paths);

        if ($replacement === VisitAction::Remove) {
            $this->assertFalse($node->get('self')->has('self'));
        } else {
            $this->assertInstanceOf(Sequence::class, $node->get('self')->get('self'));
            $this->assertCount(0, $node->get('self')->get('self'));
        }
    }

    /**
     * Supply replacements that remove or sever the original array reference.
     */
    public static function arrayReplacements(): array
    {
        return [[VisitAction::Remove], [[]]];
    }

    public function testAnUnchangedRecursiveArrayUnderAReplacerIsDepthBounded(): void
    {
        $array = [];
        $array['self'] = &$array;
        $this->expectException(DepthLimitException::class);
        $this->expectExceptionMessage('construction depth');

        (new CreateContext(Schema::core(), new CreateOptions(maxDepth: 4, replacer: fn ($key, $value) => $value)))->build($array);
    }

    public function testPlainRecursiveArraysAreRejectedWithoutWaitingForTheDepthLimit(): void
    {
        $array = [];
        $array['self'] = &$array;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Recursive PHP arrays');

        (new CreateContext(Schema::core()))->build($array);
    }

    public function testAcyclicArrayReferencesAreCopiedAsOrdinaryValues(): void
    {
        $shared = ['value'];
        $array = [&$shared, &$shared];
        $node = (new CreateContext(Schema::core()))->build($array);

        $this->assertNotSame($node->get(0), $node->get(1));
        $this->assertSame('value', $node->get(1)->get(0)->value);
        $this->assertNull($node->get(0)->anchor);
    }

    public function testReplacersPreserveOriginalIndexesAndDistinguishNullFromRemoval(): void
    {
        $paths = [];
        $options = new CreateOptions(replacer: function ($key, $value, $path) use (&$paths) {
            $paths[] = $path;

            return $key === 1 ? VisitAction::Remove : $value;
        });
        $node = (new CreateContext(Schema::core(), $options))->build([null, 'removed', ['kept']]);

        $this->assertSame([[], [0], [1], [2], [2, 0]], $paths);
        $this->assertCount(2, $node);
        $this->assertNull($node->get(0)->value);
        $this->assertSame('kept', $node->get(1)->get(0)->value);
        $this->expectException(InvalidArgumentException::class);

        (new CreateContext(Schema::core(), new CreateOptions(replacer: fn () => VisitAction::Skip)))->build('value');
    }

    public function testCollectionTagsCreateTheirNativeProjectionsAsRepresentationNodes(): void
    {
        $schema = Schema::core();
        $ordered = (new CreateContext($schema, new CreateOptions(tag: '!!omap')))->build(['zero', 'one']);
        $pairs = (new CreateContext($schema, new CreateOptions(tag: '!!pairs')))->build([['key', 'first'], ['key' => 'second']]);
        $set = (new CreateContext($schema, new CreateOptions(tag: '!!set')))->build(['one', 'two']);

        $this->assertInstanceOf(OrderedMap::class, $ordered);
        $this->assertSame('zero', $ordered->get(0)->get(0)->value);
        $this->assertSame('one', $ordered->get(1)->get(1)->value);
        $this->assertInstanceOf(Pairs::class, $pairs);
        $this->assertSame('first', $pairs->get(0)->get('key')->value);
        $this->assertSame('second', $pairs->get(1)->get('key')->value);
        $this->assertInstanceOf(Set::class, $set);
        $this->assertNull($set->get('one')->value);
        $this->assertNull($set->get('two')->value);
    }

    public function testOrderedMapsRejectDuplicateIteratorKeys(): void
    {
        $entries = (function () {
            yield 'same' => 1;
            yield 'same' => 2;
        })();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Ordered map keys must be unique.');

        (new CreateContext(Schema::core(), new CreateOptions(tag: '!!omap')))->build($entries);
    }

    public function testCollectionKeyComparisonsHonorRaisedConstructionLimits(): void
    {
        $first = 'first';
        $second = 'second';

        for ($depth = 0; $depth < 513; ++$depth) {
            $first = [$first];
            $second = [$second];
        }

        $schema = Schema::core();
        $set = (new CreateContext($schema, new CreateOptions(tag: '!!set', maxDepth: 600)))->build([$first, $second]);
        $entries = (function () use ($first, $second) {
            yield $first => 'one';
            yield $second => 'two';
        })();
        $ordered = (new CreateContext($schema, new CreateOptions(tag: '!!omap', maxDepth: 600)))->build($entries);

        $this->assertCount(2, $set);
        $this->assertTrue($set->has($second, 600));
        $this->assertCount(2, $ordered);
        $this->assertSame('two', $ordered->get(1)->get($second, 600)->value);
    }

    public function testRowWrappersCountTowardsConstructionDepthAndNodeLimits(): void
    {
        $options = new CreateOptions(tag: '!!pairs', maxDepth: 3, maxNodes: 4);
        $node = (new CreateContext(Schema::core(), $options))->build([['key', 'value']]);

        $this->assertInstanceOf(Mapping::class, $node->get(0));
        $this->expectException(OverflowException::class);
        $this->expectExceptionMessage('node count');

        (new CreateContext(Schema::core(), new CreateOptions(tag: '!!pairs', maxNodes: 3)))->build([['key', 'value']]);
    }

    public function testUnknownObjectsAreNotReflected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(self::class);

        (new CreateContext(Schema::core()))->build($this);
    }
}

enum CreationState: string
{
    case Ready = 'ready';
}

enum CreationMode
{
    case Automatic;
}

class SerializedCreationValue implements JsonSerializable
{
    /**
     * Hold a value supplied through explicit JSON serialization.
     */
    public function __construct(private mixed $value)
    {
    }

    /**
     * Return the configured native value without reflecting this object.
     */
    public function jsonSerialize(): mixed
    {
        return $this->value;
    }
}

class CreationStateTag extends StringTag
{
    /**
     * Return the domain tag name.
     */
    public function name(): string
    {
        return '!state';
    }

    /**
     * Identify domain enums before their scalar fallback.
     */
    public function identifies(mixed $value): bool
    {
        return $value instanceof CreationState;
    }

    /**
     * Accept the domain payload without converting its enum identity.
     */
    public function validate(mixed $value): void
    {
        if (! $value instanceof CreationState) {
            $this->rejectValue($value);
        }
    }
}
