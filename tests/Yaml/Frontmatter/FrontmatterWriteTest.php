<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Frontmatter;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\BlockCollection;
use Hypervel\Yaml\Cst\Document as CstDocument;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Cst\ScalarTokens;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Frontmatter;
use Hypervel\Yaml\Frontmatter\Delimiters;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\MappingTag;
use Hypervel\Yaml\Schema\Tags\StringTag;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use OverflowException;

use function array_map;
use function implode;
use function is_array;
use function iterator_to_array;

class FrontmatterWriteTest extends TestCase
{
    public function testDumpsAssociativeAndSequentialIntegerKeyedArraysAsMappings(): void
    {
        $associative = Frontmatter::dump(['title' => 'Intro', 'order' => 1], "# Hello\n");
        $this->assertSame("---\ntitle: Intro\norder: 1\n---\n# Hello\n", $associative);
        $this->assertSame(['title' => 'Intro', 'order' => 1], Frontmatter::parse($associative));
        $this->assertSame("# Hello\n", Frontmatter::strip($associative));

        $sequential = Frontmatter::dump([0 => 'first', 1 => 'second'], "Body\n");
        $this->assertSame("---\n0: first\n1: second\n---\nBody\n", $sequential);
        $this->assertSame([0 => 'first', 1 => 'second'], Frontmatter::parse($sequential));
    }

    public function testDumpsEmptyArrayByDefaultAndHonorsReplacerTagAndDirectives(): void
    {
        $empty = Frontmatter::dump([], "Body\n");
        $this->assertSame("---\n---\nBody\n", $empty);

        $parts = Frontmatter::split($empty);
        $this->assertTrue($parts->hasFrontmatter());
        $this->assertSame('', $parts->rawYaml());
        $this->assertSame([], $parts->metadata());
        $this->assertSame("Body\n", $parts->body());

        $replaced = Frontmatter::dump(
            [],
            "Body\n",
            options: new DumpOptions(directives: true),
            creation: new CreateOptions(replacer: static fn (mixed $key, mixed $value): mixed => $key === null ? ['title' => 'Intro'] : $value),
            delimiters: new Delimiters('~~~'),
        );
        $this->assertSame("~~~\n---\ntitle: Intro\n~~~\nBody\n", $replaced);
        $this->assertSame(['title' => 'Intro'], Frontmatter::parse($replaced, delimiters: new Delimiters('~~~')));

        $tildeDirectives = Frontmatter::dump([], "Body\n", options: new DumpOptions(directives: true), delimiters: new Delimiters('~~~'));
        $this->assertSame("~~~\n---\n{}\n~~~\nBody\n", $tildeDirectives);
        $this->assertSame([], Frontmatter::parse($tildeDirectives, delimiters: new Delimiters('~~~')));

        try {
            Frontmatter::dump(
                [],
                "Body\n",
                options: new DumpOptions(directives: true),
                creation: new CreateOptions(maxNodes: 0),
                delimiters: new Delimiters('~~~'),
            );
            $this->fail('Expected OverflowException when maxNodes is 0 and an empty mapping node is constructed.');
        } catch (OverflowException $exception) {
            $this->assertStringContainsString('node count', $exception->getMessage());
        }

        $yaml11 = Frontmatter::dump([], "Body\n", creation: new CreateOptions(version: Version::Yaml11), delimiters: new Delimiters('---', '...'));
        $this->assertSame("---\n%YAML 1.1\n---\n{}\n...\nBody\n", $yaml11);
        $this->assertSame([], Frontmatter::parse($yaml11, delimiters: new Delimiters('---', '...')));

        $this->expectException(DumpException::class);
        Frontmatter::dump([], "Body\n", options: new DumpOptions(directives: true));
    }

    public function testDumpsEmptyArrayWithYaml11UnderConflictingTripleDashThrows(): void
    {
        $this->expectException(DumpException::class);
        Frontmatter::dump([], "Body\n", creation: new CreateOptions(version: Version::Yaml11));
    }

    public function testDumpsPlainMappingAndCommentOnlyDocuments(): void
    {
        $mappingDocument = Yaml::parseDocument("title: 'Intro' # heading\n");
        $dumped = Frontmatter::dump($mappingDocument, "Body\n");
        $this->assertSame("---\ntitle: 'Intro' # heading\n---\nBody\n", $dumped);

        $commentOnly = Yaml::parseDocument("# intro\n");
        $dumpedComment = Frontmatter::dump($commentOnly, "Body\n");
        $this->assertSame("---\n# intro\n---\nBody\n", $dumpedComment);
        $this->assertSame([], Frontmatter::parse($dumpedComment));

        $withDirectives = Frontmatter::dump($commentOnly, "Body\n", options: new DumpOptions(directives: true), delimiters: new Delimiters('~~~'));
        $this->assertSame("~~~\n---\n# intro\n{}\n~~~\nBody\n", $withDirectives);
        $this->assertSame([], Frontmatter::parse($withDirectives, delimiters: new Delimiters('~~~')));

        $commentWithEnd = Yaml::parseDocument("---\n# intro\n...\n");
        $withEndTilde = Frontmatter::dump($commentWithEnd, "Body\n", options: new DumpOptions(directives: false), delimiters: new Delimiters('~~~'));
        $this->assertStringContainsString("...\n", $withEndTilde);
        $this->assertSame([], Frontmatter::parse($withEndTilde, delimiters: new Delimiters('~~~')));

        try {
            Frontmatter::dump($commentWithEnd, "Body\n", options: new DumpOptions(directives: false), delimiters: new Delimiters('---', '...'));
            $this->fail('Expected DumpException for colliding ... end marker.');
        } catch (DumpException $exception) {
            $this->assertStringContainsString('...', $exception->getMessage());
        }
    }

    public function testRejectsInvalidAndNonMappingDocumentsAndReplacersOnDump(): void
    {
        try {
            Frontmatter::dump(Yaml::parseDocument("a: [unclosed\n"));
            $this->fail('Expected ParseException for invalid document.');
        } catch (ParseException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $invalidDocuments = [
            'sequence' => Document::from(['a', 'b']),
            'set' => Yaml::parseDocument("!!set\n? red\n"),
            'explicit null' => Yaml::parseDocument("null\n"),
            'scalar' => Document::from('hello'),
            'alias' => new Document(new Alias('a'), Schema::core()),
        ];

        foreach ($invalidDocuments as $label => $document) {
            try {
                Frontmatter::dump($document);
                $this->fail("Expected DumpException for {$label} document.");
            } catch (DumpException $exception) {
                $this->assertStringContainsString('mapping', $exception->getMessage());
            }
        }

        try {
            Frontmatter::dump(['a' => 1], creation: new CreateOptions(replacer: static fn (mixed $key, mixed $value): mixed => $key === null ? 'scalar' : $value));
            $this->fail('Expected DumpException for scalar replacer root.');
        } catch (DumpException $exception) {
            $this->assertStringContainsString('mapping', $exception->getMessage());
        }

        try {
            Frontmatter::dump(['a' => 1], creation: new CreateOptions(replacer: static fn (mixed $key, mixed $value): mixed => $key === null ? VisitAction::Remove : $value));
            $this->fail('Expected DumpException for removed replacer root.');
        } catch (DumpException $exception) {
            $this->assertStringContainsString('mapping', $exception->getMessage());
        }

        try {
            Frontmatter::dump(['a' => 1], creation: new CreateOptions(replacer: static fn (mixed $key, mixed $value): mixed => $key === null ? VisitAction::Stop : $value));
            $this->fail('Expected InvalidArgumentException for traversal control replacer root.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('VisitAction::Remove', $exception->getMessage());
        }

        try {
            Frontmatter::dump(['a', 'b'], creation: new CreateOptions(tag: 'tag:yaml.org,2002:seq'));
            $this->fail('Expected DumpException for non-mapping CreateOptions tag.');
        } catch (DumpException $exception) {
            $this->assertStringContainsString('mapping', $exception->getMessage());
        }
    }

    public function testIndependentlySuppressesRedundantStartAndEndMarkers(): void
    {
        $withStart = Yaml::parseDocument("---\ntitle: Start\n");
        $this->assertSame("---\ntitle: Start\n---\nBody\n", Frontmatter::dump($withStart, "Body\n"));

        $withEnd = Yaml::parseDocument("key: value\n...\n");
        $this->assertSame("---\nkey: value\n...\nBody\n", Frontmatter::dump($withEnd, "Body\n", delimiters: new Delimiters('---', '...')));

        $withEndComment = Yaml::parseDocument("key: value\n... # tail\n");
        $dumpedWithComment = Frontmatter::dump($withEndComment, "Body\n", delimiters: new Delimiters('---', '...'));
        $this->assertSame("---\nkey: value\n\n# tail\n...\nBody\n", $dumpedWithComment);
        $this->assertSame(['key' => 'value'], Frontmatter::parse($dumpedWithComment, delimiters: new Delimiters('---', '...')));
    }

    public function testRejectsCloserCollisionForCommentDelimiterAndRequiredDirectives(): void
    {
        $yaml11Document = Yaml::parseDocument("%YAML 1.1\n---\ntitle: Legacy\n");

        try {
            Frontmatter::dump($yaml11Document, "Body\n");
            $this->fail('Expected DumpException when %YAML 1.1 emits --- under --- closer.');
        } catch (DumpException $exception) {
            $this->assertStringContainsString('---', $exception->getMessage());
        }

        $underTilde = Frontmatter::dump($yaml11Document, "Body\n", delimiters: new Delimiters('~~~'));
        $this->assertStringStartsWith("~~~\n%YAML 1.1\n---\ntitle: Legacy\n~~~\n", $underTilde);
        $this->assertSame(['title' => 'Legacy'], Frontmatter::parse($underTilde, delimiters: new Delimiters('~~~')));

        $commentOnly = Yaml::parseDocument("#\n");
        $this->expectException(DumpException::class);
        Frontmatter::dump($commentOnly, "Body\n", delimiters: new Delimiters('#'));
    }

    public function testPreservesSignificantTrailingNewlinesInBlockScalarsAcrossRoundTrip(): void
    {
        $dumped = Frontmatter::dump(['desc' => "hello\n\n"], "Body\n");

        $this->assertSame("---\ndesc: |+\n  hello\n\n---\nBody\n", $dumped);
        $this->assertSame(['desc' => "hello\n\n"], Frontmatter::parse($dumped));
        $this->assertSame("Body\n", Frontmatter::strip($dumped));
    }

    public function testSupportsCustomNewlinesProtectsCrLfBoundaryAndRejectsInvalidNewline(): void
    {
        $crlf = Frontmatter::dump(['title' => 'Win'], "Body\r\n", newline: "\r\n");
        $this->assertSame("---\r\ntitle: Win\r\n---\r\nBody\r\n", $crlf);
        $this->assertSame(['title' => 'Win'], Frontmatter::parse($crlf));
        $this->assertSame("Body\r\n", Frontmatter::strip($crlf));

        $crWithLfBody = Frontmatter::dump(['title' => 'Mac'], "\nHello", newline: "\r");
        $parts = Frontmatter::split($crWithLfBody);
        $this->assertSame(['title' => 'Mac'], $parts->metadata());
        $this->assertSame("\nHello", $parts->body());

        $commentOnly = Yaml::parseDocument("# one\n# two\n");
        $crlfFormatter = new DumpOptions(commentFormatter: static fn (string $comment): string => "# line1\r\n# line2");

        $this->assertSame(
            "---\r\n# line1\r\n# line2\r\n---\r\nBody\r\n",
            Frontmatter::dump($commentOnly, "Body\r\n", options: $crlfFormatter, newline: "\r\n"),
        );
        $this->assertSame(
            "---\n# line1\n# line2\n---\nBody\n",
            Frontmatter::dump($commentOnly, "Body\n", options: $crlfFormatter, newline: "\n"),
        );
        $this->assertSame(
            "---\n# line1\n# line2\n---\nBody\r\n",
            Frontmatter::split("---\ntitle: Old\n---\nBody\r\n")->replaceMetadata($commentOnly, options: $crlfFormatter),
        );

        $this->expectException(InvalidArgumentException::class);
        Frontmatter::dump(['title' => 'Bad'], '', newline: "\n\n");
    }

    public function testReplaceBodyPreservesMalformedHeaderAndHandlesEofAndCrLfBoundaries(): void
    {
        $malformed = "\xEF\xBB\xBF---   \r\n# keep spacing\r\ntitle:    [unclosed  \r\n---\t\r\nOld body\r\n";
        $parts = Frontmatter::split($malformed);

        $this->assertSame(
            "\xEF\xBB\xBF---   \r\n# keep spacing\r\ntitle:    [unclosed  \r\n---\t\r\nNew body\r\n",
            $parts->replaceBody("New body\r\n"),
        );

        $eofParts = Frontmatter::split("---\r\ntitle: Hi\r\n---");
        $this->assertSame("---\r\ntitle: Hi\r\n---", $eofParts->replaceBody(''));
        $updatedEof = $eofParts->replaceBody('Hello');
        $this->assertSame("---\r\ntitle: Hi\r\n---\r\nHello", $updatedEof);
        $this->assertSame('Hello', Frontmatter::strip($updatedEof));

        $crParts = Frontmatter::split("---\rtitle: Hi\r---\rOld");
        $updatedCr = $crParts->replaceBody("\nHello");
        $this->assertSame("\nHello", Frontmatter::split($updatedCr)->body());
        $this->assertSame(['title' => 'Hi'], Frontmatter::parse($updatedCr));

        $this->assertSame('Only body', Frontmatter::split('Original')->replaceBody('Only body'));
    }

    public function testReplaceMetadataPreservesBodyEnvelopeAndAddsLfHeaderOnHeaderlessInput(): void
    {
        $source = "\xEF\xBB\xBF---\r\ntitle: 'Old' # keep\r\n---\r\n\r\n# Body\r\n";
        $parts = Frontmatter::split($source);
        $document = $parts->parseDocument();
        $this->assertNotNull($document);
        $document->set('title', 'New');

        $updated = $parts->replaceMetadata($document);
        $this->assertSame("\xEF\xBB\xBF---\r\ntitle: 'New' # keep\r\n---\r\n\r\n# Body\r\n", $updated);

        $headerlessBom = "\xEF\xBB\xBF# Title\r\nBody\r\n";
        $added = Frontmatter::split($headerlessBom)->replaceMetadata(['title' => 'Added']);
        $this->assertSame("\xEF\xBB\xBF---\ntitle: Added\n---\n# Title\r\nBody\r\n", $added);
        $this->assertSame(['title' => 'Added'], Frontmatter::parse($added));
        $this->assertSame("# Title\r\nBody\r\n", Frontmatter::strip($added));

        $eofEmpty = Frontmatter::split("---\ntitle: Old\n---");
        $this->assertSame("---\ntitle: New\n---", $eofEmpty->replaceMetadata(['title' => 'New']));

        $crWithLfBody = Frontmatter::split("---\rtitle: Old\r---\r\n\nBody");
        $updatedCr = $crWithLfBody->replaceMetadata(['title' => 'New']);
        $this->assertSame(['title' => 'New'], Frontmatter::parse($updatedCr));
        $this->assertSame("\nBody", Frontmatter::strip($updatedCr));
    }

    public function testReplaceRawYamlSupportsByteExactCstEditsAndProtectsBoundaries(): void
    {
        $source = "\xEF\xBB\xBF---  \r\ntitle:    'Old'  # intro\r\norder:   1\r\n---  \r\nBody\r\n";
        $parts = Frontmatter::split($source);
        $tokens = iterator_to_array((new Parser)->parse($parts->rawYaml() ?? ''));

        $rootDocument = $tokens[0];
        $this->assertInstanceOf(CstDocument::class, $rootDocument);
        $collection = $rootDocument->value;
        $this->assertInstanceOf(BlockCollection::class, $collection);
        $firstItem = $collection->items[0];
        $this->assertNotNull($firstItem->value);
        $firstItem->value = ScalarTokens::replace($firstItem->value, 'New');

        $reconstructed = implode('', array_map(static fn ($token): string => $token->toSource(), $tokens));
        $updated = $parts->replaceRawYaml($reconstructed);

        $this->assertSame("\xEF\xBB\xBF---  \r\ntitle:    'New'  # intro\r\norder:   1\r\n---  \r\nBody\r\n", $updated);

        $this->assertSame("---\ntitle: New\n---\nBody", Frontmatter::split("---\ntitle: Old\n---\nBody")->replaceRawYaml('title: New'));

        $crOpen = Frontmatter::split("---\rtitle: Old\r---\rBody");
        $updatedCr = $crOpen->replaceRawYaml("\ntitle: New\r");
        $this->assertSame("\ntitle: New\r", Frontmatter::split($updatedCr)->rawYaml());
        $this->assertSame('Body', Frontmatter::split($updatedCr)->body());

        $headerless = Frontmatter::split("\xEF\xBB\xBFBody");
        $this->assertSame("\xEF\xBB\xBF---\ntitle: New\n---\nBody", $headerless->replaceRawYaml("title: New\n"));

        $this->expectException(DumpException::class);
        $parts->replaceRawYaml("title: New\n---  \nmore: true\n");
    }

    public function testReplaceMetadataHandlesArrayDocumentWithEntryReplacerRemovingAllEntries(): void
    {
        $dumped = Frontmatter::dump(
            ['drop' => true],
            "Body\n",
            creation: new CreateOptions(replacer: static fn (mixed $key, mixed $value): mixed => $key === 'drop' ? VisitAction::Remove : $value),
        );

        $this->assertSame("---\n---\nBody\n", $dumped);
        $this->assertSame([], Frontmatter::parse($dumped));
    }

    public function testDumpsEmptyMappingDocumentExplicitly(): void
    {
        $mappingDocument = new Document(new Mapping(Schema::core()), Schema::core());

        $this->assertSame("---\n{}\n---\nBody\n", Frontmatter::dump($mappingDocument, "Body\n"));
    }

    public function testHonorsCustomMappingSchemaTagsIncludingWhenEmptied(): void
    {
        $makeRecordTag = static fn (bool $matchLists = false): MappingTag => new class($matchLists) extends MappingTag {
            public function __construct(private readonly bool $matchLists)
            {
            }

            public function name(): string
            {
                return '!record';
            }

            public function identifies(mixed $value): bool
            {
                return $this->matchLists ? is_array($value) : parent::identifies($value);
            }
        };

        $customOnlySchema = Schema::custom([$makeRecordTag(), new StringTag]);
        $dumped = Frontmatter::dump(['title' => 'Intro'], "Body\n", creation: new CreateOptions(schema: $customOnlySchema));
        $this->assertSame("---\n!record\ntitle: Intro\n---\nBody\n", $dumped);
        $this->assertSame(['title' => 'Intro'], Frontmatter::parse($dumped, new ParseOptions(schema: $customOnlySchema)));

        $emptiedByReplacer = Frontmatter::dump(
            ['drop' => 'x'],
            "Body\n",
            creation: new CreateOptions(
                schema: $customOnlySchema,
                replacer: static fn (mixed $key, mixed $value): mixed => $key === 'drop' ? VisitAction::Remove : $value,
            ),
        );
        $this->assertSame("---\n!record {}\n---\nBody\n", $emptiedByReplacer);
        $this->assertSame([], Frontmatter::parse($emptiedByReplacer, new ParseOptions(schema: $customOnlySchema)));

        $this->assertSame(
            "---\n---\nBody\n",
            Frontmatter::dump([], "Body\n", creation: new CreateOptions(schema: $customOnlySchema)),
        );

        $precedingSchema = Schema::core()->withTags(static fn (array $tags): array => [$makeRecordTag(true), ...$tags]);
        $this->assertSame(
            "---\n!record {}\n---\nBody\n",
            Frontmatter::dump([], "Body\n", creation: new CreateOptions(schema: $precedingSchema)),
        );
        $this->assertSame(
            "---\n!record\n0: first\n1: second\n---\nBody\n",
            Frontmatter::dump([0 => 'first', 1 => 'second'], "Body\n", creation: new CreateOptions(schema: $precedingSchema)),
        );
    }
}
