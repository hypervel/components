<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\OrderedMap;
use Hypervel\Yaml\Nodes\Pairs;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\Directives;
use Hypervel\Yaml\Parsing\NodeComposer;
use Hypervel\Yaml\Parsing\NodeProperties;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\MappingTag;
use Hypervel\Yaml\Schema\Tags\UnknownCollectionTag;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function iterator_to_array;
use function str_repeat;

class NodeComposerTest extends TestCase
{
    public function testBlockCollectionsResolveNestedTypedValuesAndEmptyItems(): void
    {
        [$node, $diagnostics, $composer] = $this->compose("name: Build\nsteps:\n  - run: echo hello\n  -\n");

        $this->assertSame([], $diagnostics);
        $this->assertInstanceOf(Mapping::class, $node);
        $this->assertSame('Build', $node->get('name')->value);
        $this->assertInstanceOf(Sequence::class, $node->get('steps'));
        $this->assertSame('echo hello', $node->get('steps')->get(0)->get('run')->value);
        $this->assertNull($node->get('steps')->get(1)->value);
        $this->assertSame(9, $composer->nodeCount);
    }

    public function testFlowSequencePairsKeepTheirMappingParentAndSource(): void
    {
        [$node, $diagnostics, $composer, $source] = $this->compose('[one, key: value, {other: true}]', new ParseOptions(keepSourceTokens: true));

        $this->assertSame([], $diagnostics);
        $this->assertSame('one', $node->get(0)->value);
        $this->assertSame('value', $node->get(1)->get('key')->value);
        $this->assertTrue($node->get(1)->flow);
        $this->assertSame([6, 16, 16], $node->get(1)->range);
        $this->assertSame($source->value->items[1], $node->get(1)->getPair('key')->sourceToken);
        $this->assertTrue($node->get(2)->get('other')->value);
        $this->assertSame(8, $composer->nodeCount);
    }

    public function testExplicitKeysAndMissingValuesRemainNodes(): void
    {
        [$node, $diagnostics] = $this->compose("? [one, two]\n: value\n? empty\n");

        $this->assertSame([], $diagnostics);
        $pairs = iterator_to_array($node->pairs());
        $this->assertInstanceOf(Sequence::class, $pairs[0]->key);
        $this->assertSame('value', $pairs[0]->value->value);
        $this->assertNull($pairs[1]->value->value);
        $this->assertNotNull($pairs[1]->value->range);
    }

    public function testDuplicatesAreRetainedAndUseCanonicalYamlKeyEquality(): void
    {
        [$node, $diagnostics] = $this->compose('{0xff: first, 255: second, "255": text}');

        $this->assertCount(3, $node);
        $this->assertCount(1, $diagnostics);
        $this->assertSame('DUPLICATE_KEY', $diagnostics[0]->code);
        $this->assertSame([14, 17], $diagnostics[0]->range);
        $this->assertSame('text', $node->get('255')->value);
        $this->assertSame('second', iterator_to_array($node->pairs())[1]->value->value);
    }

    public function testStringKeysChangeScalarResolutionAndRejectCollectionKeys(): void
    {
        [$node, $diagnostics] = $this->compose('{!!int 42: value, ? [a]: b}', new ParseOptions(stringKeys: true));

        $this->assertSame('value', $node->get('42')->value);
        $this->assertSame('tag:yaml.org,2002:str', $node->getPair('42')->key->tag);
        $this->assertSame(['NON_STRING_KEY'], array_column($diagnostics, 'code'));
    }

    public function testAnchorsAndAliasesRetainNamesPropertiesAndRanges(): void
    {
        [$node, $diagnostics, $composer] = $this->compose("[&entry {key: value}, *entry] # end\n");

        $this->assertSame([], $diagnostics);
        $this->assertSame('entry', $node->get(0)->anchor);
        $this->assertInstanceOf(Alias::class, $node->get(1));
        $this->assertSame('entry', $node->get(1)->name);
        $this->assertSame([22, 28, 28], $node->get(1)->range);
        $this->assertSame(' end', $node->comment);
        $this->assertTrue($composer->hasAliases);
    }

    public function testEmptyScalarCommentsAndTokenRetentionUseActualSourceNodes(): void
    {
        [$node, $diagnostics, , $source] = $this->compose("--- # before\nkey: &empty # omitted\nnext: text\n", new ParseOptions(keepSourceTokens: true));

        $this->assertSame([], $diagnostics);
        $this->assertSame(' before', $node->commentBefore);
        $this->assertSame('empty', $node->get('key')->anchor);
        $this->assertSame(' omitted', $node->get('key')->comment);
        $this->assertNull($node->get('key')->sourceToken);
        $this->assertSame($source->value, $node->sourceToken);
        $this->assertSame($source->value->items[1]->value, $node->get('next')->sourceToken);
    }

    #[DataProvider('lineBreaks')]
    public function testFlowCommentsAttachToThePreviousValueAndTheNextKey(string $break): void
    {
        [$node, $diagnostics] = $this->compose('{a: 1, # first' . $break . '# second' . $break . 'b: 2}');

        $this->assertSame([], $diagnostics);
        $this->assertSame(' first', $node->get('a')->comment);
        $this->assertSame(' second', $node->getPair('b')->key->commentBefore);
    }

    /**
     * Supply the physical line endings accepted by the lexer.
     */
    public static function lineBreaks(): array
    {
        return [["\n"], ["\r\n"], ["\r"]];
    }

    #[DataProvider('collectionTags')]
    public function testKnownCollectionTagsPreserveTheirRepresentation(string $source, string $class): void
    {
        [$node, $diagnostics] = $this->compose($source);

        $this->assertSame([], $diagnostics);
        $this->assertInstanceOf($class, $node);

        if ($node instanceof Set) {
            $this->assertNull($node->get('one')->value);
            $this->assertSame('empty', $node->get('one')->anchor);
        } else {
            $this->assertInstanceOf(Mapping::class, $node->get(0));
            $this->assertSame('entry', $node->get(0)->anchor);
            $this->assertSame(1, $node->get(0)->get('one')->value);
        }
    }

    /**
     * Supply built-in collection tags with metadata on their retained child nodes.
     */
    public static function collectionTags(): array
    {
        return [
            ['!!set {one: &empty null}', Set::class],
            ["!!set\none: &empty null\n", Set::class],
            ['!!pairs [&entry {one: 1}, {one: 2}]', Pairs::class],
            ['!!omap [&entry {one: 1}, {two: 2}]', OrderedMap::class],
        ];
    }

    public function testInvalidTaggedRowsAndValuesRemainAvailableWithDiagnostics(): void
    {
        [$set, $setDiagnostics] = $this->compose('!!set {one: !!str null}');
        [$pairs, $pairDiagnostics] = $this->compose('!!pairs [wrong, {}, {a: 1, b: 2}]');

        $this->assertSame('null', $set->get('one')->value);
        $this->assertCount(1, $setDiagnostics);
        $this->assertCount(3, $pairs);
        $this->assertSame('wrong', $pairs->get(0)->value);
        $this->assertCount(3, $pairDiagnostics);
    }

    public function testUnknownCollectionTagsKeepTheirNameKindAndChildren(): void
    {
        [$node, $diagnostics] = $this->compose('!Ref {key: value}');

        $this->assertInstanceOf(UnknownCollectionTag::class, $node->definition);
        $this->assertSame('!Ref', $node->definition->name());
        $this->assertSame('!Ref', $node->tag);
        $this->assertSame('value', $node->get('key')->value);
        $this->assertSame(Severity::Warning, $diagnostics[0]->severity);
    }

    public function testCustomCollectionResolversKeepTheirSubclassAndPropagateExceptions(): void
    {
        $tag = new ComposedRecordTag;
        [$node, $diagnostics] = $this->compose('!record {key: value}', new ParseOptions(schema: Schema::core()->withTags([$tag])));

        $this->assertSame([], $diagnostics);
        $this->assertInstanceOf(ComposedRecord::class, $node);
        $this->assertTrue($node->resolved);
        $this->assertSame('value', $node->get('key')->value);
        $this->assertSame('!record', $node->tag);
        $this->assertSame([8, 20, 20], $node->range);

        $error = new RuntimeException('Application resolver failure.');
        $tag->failure = $error;

        try {
            $this->compose('!record {}', new ParseOptions(schema: Schema::core()->withTags([$tag])));
            $this->fail('The resolver exception was not propagated.');
        } catch (RuntimeException $caught) {
            $this->assertSame($error, $caught);
        }
    }

    #[DataProvider('invalidSources')]
    public function testPresentationAndTagErrorsRemainRecoverable(string $source, string $code): void
    {
        [$node, $diagnostics] = $this->compose($source);

        $this->assertNotNull($node);
        $this->assertContains($code, array_column($diagnostics, 'code'));
    }

    /**
     * Supply malformed presentation and mismatched node properties.
     */
    public static function invalidSources(): array
    {
        return [
            ['[one, two', 'MISSING_CHAR'],
            ['[one,, two]', 'UNEXPECTED_TOKEN'],
            ['[, one]', 'UNEXPECTED_TOKEN'],
            ['{one: 1 two: 2}', 'BLOCK_IN_FLOW'],
            ['!!int {one: 1}', 'BAD_COLLECTION_TYPE'],
            ['!!set [one]', 'BAD_COLLECTION_TYPE'],
            ['[& *name]', 'ALIAS_PROPS'],
            ['[& value]', 'BAD_ALIAS'],
            ["one: two: three\n", 'BLOCK_AS_IMPLICIT_KEY'],
            ["[one\n : two]", 'MULTILINE_IMPLICIT_KEY'],
            ["[one\r : two]", 'MULTILINE_IMPLICIT_KEY'],
        ];
    }

    public function testSimpleKeyLimitsCountCodePointsRatherThanUtf8Bytes(): void
    {
        [, $allowed] = $this->compose(str_repeat('é', 1024) . ': value');
        [, $rejected] = $this->compose(str_repeat('é', 1025) . ': value');
        [, $relaxed] = $this->compose(str_repeat('é', 1025) . ': value', new ParseOptions(strict: false));

        $this->assertSame([], $allowed);
        $this->assertSame(['KEY_OVER_1024_CHARS'], array_column($rejected, 'code'));
        $this->assertSame([], $relaxed);
    }

    public function testCompositionAndCollectionValidationUseTheConfiguredComparisonLimit(): void
    {
        $first = str_repeat('[', 513) . 'first' . str_repeat(']', 513);
        $second = str_repeat('[', 513) . 'second' . str_repeat(']', 513);
        $options = new ParseOptions(maxDepth: 600);
        [$mapping, $diagnostics] = $this->compose("{? {$first}: one, ? {$second}: two}", $options);
        [$ordered, $orderedDiagnostics] = $this->compose("!!omap [{? {$first}: one}, {? {$second}: two}]", $options);

        $this->assertSame([], $diagnostics);
        $this->assertSame([], $orderedDiagnostics);
        $this->assertCount(2, $mapping);
        $this->assertCount(2, $ordered);
        $copy = $mapping->copy(600);
        $key = $copy->pairs()->current()->key;
        $this->assertSame('one', $mapping->get($key, 600)->value);

        [$shallow] = $this->compose('{key: value}', new ParseOptions(maxDepth: 2));
        $shallow->set([['nested']], 'added');
        $this->assertSame('added', $shallow->get([['nested']])->value);
    }

    #[DataProvider('limits')]
    public function testLimitsIncludeImplicitNodesAndCannotBeRecovered(string $source, ParseOptions $options, string $code): void
    {
        try {
            $this->compose($source, $options);
            $this->fail('The node limit did not stop composition.');
        } catch (ParseException $error) {
            $this->assertSame($code, $error->diagnostic->code);
        }
    }

    /**
     * Supply boundaries where composition allocates nodes absent from the CST.
     */
    public static function limits(): array
    {
        return [
            ['[key: value]', new ParseOptions(maxDepth: 2), 'DEPTH_LIMIT_EXCEEDED'],
            ['{key:}', new ParseOptions(maxNodes: 2), 'NODE_LIMIT_EXCEEDED'],
            ['[key: value]', new ParseOptions(maxNodes: 3), 'NODE_LIMIT_EXCEEDED'],
            ['null', new ParseOptions(maxNodes: 0), 'NODE_LIMIT_EXCEEDED'],
        ];
    }

    /**
     * Compose a real CST document without the stream-level diagnostic owner.
     */
    private function compose(string $source, ?ParseOptions $options = null): array
    {
        $options ??= new ParseOptions;
        $diagnostics = [];
        $onError = static function (Diagnostic $diagnostic) use (&$diagnostics): void {
            $diagnostics[] = $diagnostic;
        };
        $composer = new NodeComposer($options->schema ?? Schema::core(), new Directives($options->version), $options, $source, $onError);

        foreach ((new Parser(maxDepth: $options->maxDepth))->parse($source) as $document) {
            if (! $document instanceof Document) {
                continue;
            }

            $properties = NodeProperties::resolve($document->start, TokenType::DocumentStart, $document->value, $document->offset, onError: $onError);
            $node = $document->value === null
                ? $composer->empty($properties->end, $document->start, $properties, 1)
                : $composer->compose($document->value, $properties);

            return [$node, $diagnostics, $composer, $document];
        }

        throw new RuntimeException('The fixture did not contain a CST document.');
    }
}

class ComposedRecord extends Mapping
{
    public bool $resolved = false;
}

class ComposedRecordTag extends MappingTag
{
    public ?RuntimeException $failure = null;

    /**
     * Select this test's custom collection tag.
     */
    public function name(): string
    {
        return '!record';
    }

    /**
     * Preserve a custom mapping subclass during source composition.
     */
    public function nodeClass(): string
    {
        return ComposedRecord::class;
    }

    /**
     * Resolve the completed mapping or propagate an application failure.
     */
    public function resolve(Collection $node, ParseContext $context): Collection
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $node->resolved = true;

        return $node;
    }
}
