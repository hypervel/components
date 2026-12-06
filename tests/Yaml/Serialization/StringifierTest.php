<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Serialization;

use DateTimeImmutable;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\CollectionStyle;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Nodes\KeyComparator;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\Directives;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Serialization\Stringifier;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;

use function count;
use function substr_count;

class StringifierTest extends TestCase
{
    #[DataProvider('documents')]
    public function testFormattingPreservesRepresentationMeaning(string $source, DumpOptions $options): void
    {
        $document = Yaml::parseDocument($source)->throwIfInvalid();
        $output = (new Stringifier($document, $options))->stringify();
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $this->assertTrue((new KeyComparator)->equals($document->value, $parsed->value), $output);
        $this->assertStringEndsWith("\n", $output);
    }

    /**
     * Exercise scalar, collection, tag and comment formatting in each collection mode.
     */
    public static function documents(): iterable
    {
        $sources = [
            'mapping' => "name: Build\non: [push, pull_request]\njobs:\n  test:\n    runs-on: ubuntu-latest\n    steps:\n      - run: |\n          composer install\n          composer test\n",
            'empty' => '{}',
            'empty sequence' => '[]',
            'scalar root' => 'hello',
            'null' => 'null',
            'nested' => '{a: [[1, 2], {b: false}], c: {d: [null, true]}}',
            'complex keys' => "? [a, b]\n: [c, d]\n? {x: y}\n: z",
            'block key' => "? |\n  first\n  second\n: value",
            'set' => "!!set\n? one\n? two",
            'pairs' => '!!pairs [{a: one}, {a: two}]',
            'ordered map' => '!!omap [{b: one}, {a: two}]',
            'unknown tag' => '!Thing {name: !Ref target}',
            'tag handles' => "%TAG !app! tag:example.com,2026:\n--- !app!config {name: !app!reference target}",
            'yaml 1.1' => "%YAML 1.1\n---\na: yes\nb: 052\nc: 1:00.0",
            'leading comments' => "# Document\n\n# Mapping\na: one\n\n# Next\nb: two\n",
            'key and value comments' => "a: # key\n  # before value\n  one # value\nb: two\n",
            'comments separated by carriage returns' => "a: 1 # first\r # continued comment\rb: 2\r",
            'flow comments' => "{a: one, # first\n b: [two, # item\n three]} # last\n",
            'keep scalar' => "a: |+\n  content\n\n\n# next\nb: two\n",
            'set comments' => "!!set\n? one # member\n? two",
            'root block comment' => "|-\n  content\n# End\n",
        ];

        foreach ($sources as $name => $source) {
            foreach ([new DumpOptions, new DumpOptions(collectionStyle: CollectionStyle::Flow), new DumpOptions(collectionStyle: CollectionStyle::Block, indent: 4), new DumpOptions(indentSequences: false)] as $index => $options) {
                yield $name . ':' . $index => [$source, $options];
            }
        }
    }

    #[DataProvider('blockPlacements')]
    public function testBlockBodiesUseTheirActualIndentation(int $indent, bool $sequence, ScalarStyle $style): void
    {
        $text = " leading\n\n  indented\nlast\n\n";
        $document = Document::from($sequence ? [$text] : ['script' => $text]);
        $node = $document->value->get($sequence ? 0 : 'script');
        $node->style = $style;
        $output = (new Stringifier($document, new DumpOptions(indent: $indent)))->stringify();
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $this->assertSame($text, $parsed->value->get($sequence ? 0 : 'script')->value, $output);
    }

    /**
     * Cover configured indentation and the fixed sequence indicator width.
     */
    public static function blockPlacements(): iterable
    {
        foreach ([1, 2, 4, 10] as $indent) {
            foreach ([false, true] as $sequence) {
                foreach ([ScalarStyle::Literal, ScalarStyle::Folded] as $style) {
                    yield [$indent, $sequence, $style];
                }
            }
        }
    }

    #[DataProvider('explicitCollections')]
    public function testExplicitCollectionsAlignEveryEntryWithTheFirst(string $source, int $indent): void
    {
        $document = Yaml::parseDocument($source)->throwIfInvalid();
        $output = (new Stringifier($document, new DumpOptions(indent: $indent, collectionStyle: CollectionStyle::Block)))->stringify();
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $this->assertTrue((new KeyComparator)->equals($document->value, $parsed->value), $output);
    }

    /**
     * Cover explicit indicators, properties and nesting at different indentation widths.
     */
    public static function explicitCollections(): iterable
    {
        foreach ([1, 2, 4, 10] as $indent) {
            foreach ([
                "? [a, b]\n: [c, d]",
                "? {a: b, c: d}\n: {e: f, g: h}",
                "!!set\n? [a, b]\n? [c, d]",
                "? &key [a, b]\n: &value [c, d]",
                "? !!seq [a, b]\n: !!map {c: d, e: f}",
                "? [a, b] # key comment\n: [c, d] # value comment",
                "outer:\n  ? [a, b]\n  : [c, d]",
                "- ? [a, b]\n  : [c, d]",
                "outer:\n  &key first: one\n  second: two",
                "outer:\n  !!str first: one\n  second: two",
                "? {&key first: one, second: two}\n: value",
                "outer: &mapping\n  &key first: one\n  second: two",
            ] as $index => $source) {
                yield $indent . ':' . $index => [$source, $indent];
            }
        }
    }

    public function testEmptyNullSpellingKeepsFlowSequenceEntries(): void
    {
        $values = [null, 'middle', null];
        $output = Yaml::dump($values, new DumpOptions(collectionStyle: CollectionStyle::Flow, nullString: ''));
        $this->assertSame($values, Yaml::parse($output));
    }

    public function testFlowSetCommentsFollowCommasAndDoNotRepeat(): void
    {
        $document = Yaml::parseDocument("!!set\n? one # member\n? [a, b] # collection\n? two")->throwIfInvalid();
        $output = (new Stringifier($document, new DumpOptions(collectionStyle: CollectionStyle::Flow)))->stringify();
        $this->assertStringContainsString('one, # member', $output);
        $this->assertStringContainsString('? [ a, b ], # collection', $output);
        $this->assertSame(1, substr_count($output, '# member'));
        $this->assertSame(1, substr_count($output, '# collection'));
        $this->assertSame(3, count(Yaml::parseDocument($output)->throwIfInvalid()->value));
    }

    public function testSetNullValuesWithMetadataAreNotOmitted(): void
    {
        $document = Yaml::parseDocument("!!set\none: &empty null # retained\ntwo: *empty")->throwIfInvalid();
        $output = (new Stringifier($document, new DumpOptions(collectionStyle: CollectionStyle::Flow)))->stringify();
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $this->assertSame('empty', $parsed->value->get('one')->anchor);
        $this->assertSame('empty', $parsed->value->get('two')->name);
        $this->assertStringContainsString('# retained', $output);
    }

    public function testRepeatedExplicitNodesReceiveLocalAnchorsWithoutChangingTheNodes(): void
    {
        $schema = Schema::core();
        $shared = new Mapping($schema);
        $shared->set('name', 'shared');
        $root = new Sequence($schema, [$shared, $shared]);
        $document = new Document($root, $schema);
        $output = (new Stringifier($document))->stringify();
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $this->assertSame('a1', $parsed->value->get(0)->anchor);
        $this->assertSame('a1', $parsed->value->get(1)->name);
        $this->assertNull($shared->anchor);
        $this->assertSame($output, (new Stringifier($document))->stringify());
    }

    public function testRecursiveExplicitNodesEmitAnAliasInsteadOfRecursing(): void
    {
        $schema = Schema::core();
        $root = new Sequence($schema);
        $root->push($root);
        $output = (new Stringifier(new Document($root, $schema)))->stringify();
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $this->assertSame($parsed->value->anchor, $parsed->value->get(0)->name);
        $this->assertNull($root->anchor);
    }

    public function testSuppressingTagDirectivesUsesSelfContainedTags(): void
    {
        $document = Yaml::parseDocument("%TAG !app! tag:example.com,2026:\n--- !app!thing value")->throwIfInvalid();
        $output = (new Stringifier($document, new DumpOptions(directives: false)))->stringify();
        $this->assertStringNotContainsString('%TAG', $output);
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $this->assertSame($document->value->tag, $parsed->value->tag);
    }

    public function testEmitsOnlyTagPrefixesStillUsedAfterEditing(): void
    {
        $document = Yaml::parseDocument("%TAG !used! tag:used:\n%TAG !unused! tag:unused:\n---\nname: !used!value text\n")->throwIfInvalid();
        $output = $document->toYaml();
        $this->assertStringContainsString('%TAG !used! tag:used:', $output);
        $this->assertStringNotContainsString('%TAG !unused!', $output);
        $this->assertSame('tag:used:value', Yaml::parseDocument($output)->throwIfInvalid()->value->get('name')->tag);

        $document->value->forget('name');
        $this->assertStringNotContainsString('%TAG', $document->toYaml());
        $this->assertSame('tag:used:', $document->directives->tags['!used!']);
        $this->assertSame('tag:unused:', $document->directives->tags['!unused!']);
    }

    public function testDirectiveFilteringIncludesTagsIntroducedDuringEmission(): void
    {
        $document = Document::from(new DateTimeImmutable('2026-01-01T00:00:00Z'));
        $document->directives->add('%TAG !date! tag:yaml.org,2002:time', fn (int $offset, string $message) => $this->fail($message));
        $this->assertNull($document->value->tag);
        $output = $document->toYaml();

        $this->assertStringContainsString('%TAG !date! tag:yaml.org,2002:time', $output);
        $this->assertStringContainsString('!date!stamp', $output);
        $this->assertSame($document->value->value->format('c'), Yaml::parse($output)->format('c'));
    }

    public function testSuppressingARequiredVersionDirectiveFails(): void
    {
        $document = Yaml::parseDocument("%YAML 1.1\n--- 052")->throwIfInvalid();
        $this->expectException(DumpException::class);
        (new Stringifier($document, new DumpOptions(directives: false)))->stringify();
    }

    public function testSuppressedDirectivesDoNotRequireAResetAtTheSameVersion(): void
    {
        $document = Yaml::parseDocument('!item two', new ParseOptions(version: Version::Yaml11));
        $options = new DumpOptions(directives: false);
        $output = (new Stringifier($document, $options))->stringify(new Directives(Version::Yaml11));
        $parsed = Yaml::parseDocument($output, new ParseOptions(version: Version::Yaml11))->throwIfInvalid();

        $this->assertSame("---\n!item two\n", $output);
        $this->assertSame('!item', $parsed->value->tag);
        $this->assertSame('two', $parsed->value->value);
    }
}
