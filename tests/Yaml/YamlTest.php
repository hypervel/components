<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Enums\CollectionStyle;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;

use function mb_convert_encoding;
use function strlen;
use function strpos;
use function strrpos;

class YamlTest extends TestCase
{
    public function testDumpConstructsNativeValuesWithTheRequestedSchemaAndFormatting(): void
    {
        $output = Yaml::dump(
            ['maximum' => BigInteger::fromString('18446744073709551615'), 'on' => ['push']],
            new DumpOptions(collectionStyle: CollectionStyle::Flow),
            new CreateOptions(version: Version::Yaml11),
        );
        $parsed = Yaml::parseDocument($output)->throwIfInvalid();
        $this->assertSame(Version::Yaml11, $parsed->directives->version);
        $this->assertSame('18446744073709551615', (string) $parsed->value->get('maximum')->value);
        $this->assertSame('push', $parsed->value->get('on')->get(0)->value);
        $this->assertTrue($parsed->value->flow);
    }

    public function testDumpUsesAnExistingDocumentWithoutReconstructingItsNodes(): void
    {
        $document = Yaml::parseDocument("# Workflow\njob: !Ref build")->throwIfInvalid();
        $this->assertSame($document->toYaml(), Yaml::dump($document));
        $this->assertStringContainsString('# Workflow', Yaml::dump($document));
        $this->assertStringContainsString('!Ref build', Yaml::dump($document));
    }

    public function testInvalidDocumentsCannotBeDumped(): void
    {
        $document = Yaml::parseDocument('[');
        $this->expectException(ParseException::class);
        Yaml::dump($document);
    }

    public function testDocumentParsingPreservesTypedValuesAndWarnings(): void
    {
        $document = Yaml::parseDocument("maximum: 18446744073709551615\nreference: !Ref build\n");
        $document->throwIfInvalid();

        $this->assertInstanceOf(Mapping::class, $document->value);
        $this->assertInstanceOf(BigInteger::class, $document->value->get('maximum')->value);
        $this->assertSame('18446744073709551615', (string) $document->value->get('maximum')->value);
        $this->assertSame('!Ref', $document->value->get('reference')->tag);
        $this->assertCount(1, $document->warnings);
        $this->assertSame(2, $document->warnings[0]->position->line);
    }

    public function testSingleDocumentParsingDoesNotSilentlyDiscardAdditionalDocumentsOrStreamErrors(): void
    {
        $document = Yaml::parseDocument("first\n--- second\n");

        $this->assertSame('first', $document->value->value);
        $this->assertSame('MULTIPLE_DOCS', $document->errors[0]->code);
        $this->assertSame(2, $document->errors[0]->position->line);
        $this->assertSame(6, $document->errors[0]->range[0]);
        $trailing = Yaml::parseDocument("first\n...\n%YAML 1.2\n");
        $this->assertSame('MISSING_CHAR', $trailing->errors[0]->code);
        $this->assertSame(4, $trailing->errors[0]->position->line);
    }

    public function testEmptySourceAndAnEmptyStreamRemainDifferentResults(): void
    {
        $this->assertNull(Yaml::parseDocument('')->value->value);
        $this->assertCount(0, Yaml::parseDocuments(''));
        $comments = Yaml::parseDocuments("# workflow\n");
        $this->assertCount(0, $comments);
        $this->assertSame(' workflow', $comments->comment);
        $this->assertSame(' workflow', Yaml::parseDocument("# workflow\n")->value->commentBefore);
    }

    #[DataProvider('physicalBreaks')]
    public function testDocumentSuffixesDoNotCreateDocuments(string $break): void
    {
        $source = "...{$break}...{$break}";
        $stream = Yaml::parseDocuments($source, new ParseOptions(maxNodes: 0));
        $stream->throwIfInvalid();

        $this->assertCount(0, $stream);
        $this->assertNull(Yaml::parseDocument($source)->value->value);
        $following = Yaml::parseDocument($source . "value{$break}");
        $following->throwIfInvalid();
        $this->assertSame('value', $following->value->value);

        $explicit = Yaml::parseDocuments("---{$break}" . $source);
        $explicit->throwIfInvalid();
        $this->assertCount(1, $explicit);
        $this->assertNull($explicit->documents[0]->value->value);
        $this->assertSame(strlen("---{$break}...{$break}"), $explicit->documents[0]->range[2]);
    }

    /**
     * Supply the physical line breaks recognized by YAML 1.2.
     */
    public static function physicalBreaks(): array
    {
        return [["\n"], ["\r\n"], ["\r"]];
    }

    public function testOnlyAnExactUnindentedSuffixEndsTheStreamWithoutAValue(): void
    {
        $this->assertCount(0, Yaml::parseDocuments('...'));
        $this->assertSame('...word', Yaml::parseDocument('...word')->value->value);
        $this->assertSame('...', Yaml::parseDocument(' ...')->value->value);
        $document = Yaml::parseDocument("...\n--- x\n");
        $document->throwIfInvalid();
        $this->assertSame('x', $document->value->value);
        $this->assertNull($document->commentBefore);
        $this->assertNull($document->value->commentBefore);
    }

    public function testSuffixCommentsRemainOutsideAnAlreadyEndedDocument(): void
    {
        $prefix = "--- a\n... # end\n";
        $source = $prefix . "# between\n... # suffix\n# trailing\n";
        $stream = Yaml::parseDocuments($source);
        $stream->throwIfInvalid();

        $this->assertCount(1, $stream);
        $this->assertSame(strlen($prefix), $stream->documents[0]->range[2]);
        $this->assertSame(' end', $stream->documents[0]->comment);
        $this->assertSame(" between\n suffix\n trailing", $stream->comment);
        $document = Yaml::parseDocument($source);
        $this->assertSame(strlen($prefix), $document->range[2]);
        $this->assertSame(" end\n between\n suffix\n trailing", $document->comment);

        $empty = Yaml::parseDocuments("# before\n... # suffix\n");
        $empty->throwIfInvalid();
        $this->assertCount(0, $empty);
        $this->assertSame(" before\n suffix", $empty->comment);
        $next = Yaml::parseDocuments($source . "--- b\n");
        $next->throwIfInvalid();
        $this->assertSame(" between\n suffix\n trailing", $next->documents[1]->commentBefore);
        $this->assertNull($next->comment);
    }

    public function testSuffixContentAndPendingDirectivesStillProduceErrorsWithoutPhantomDocuments(): void
    {
        $suffix = Yaml::parseDocuments("... value\n");
        $this->assertCount(0, $suffix);
        $this->assertSame('UNEXPECTED_TOKEN', $suffix->errors[0]->code);
        $source = "a\n...\n%YAML 1.1\n...\n--- yes\n";
        $stream = Yaml::parseDocuments($source);
        $this->assertCount(2, $stream);
        $this->assertSame([], $stream->documents[0]->errors);
        $this->assertTrue($stream->documents[1]->value->value);
        $this->assertSame('MISSING_CHAR', $stream->documents[1]->errors[0]->code);
        $this->assertSame(strrpos($source, '...'), $stream->documents[1]->errors[0]->range[0]);
        $unfinished = Yaml::parseDocuments("%YAML 1.2\n...\n");
        $this->assertCount(0, $unfinished);
        $this->assertSame('MISSING_CHAR', $unfinished->errors[0]->code);
        $this->assertSame(10, $unfinished->errors[0]->range[0]);
    }

    public function testSingleDocumentParsingStillCountsItsSynthesizedRootAfterSuffixes(): void
    {
        try {
            Yaml::parseDocument("...\n", new ParseOptions(maxNodes: 0));
            $this->fail('A synthesized root bypassed the node limit.');
        } catch (ParseException $exception) {
            $this->assertSame('NODE_LIMIT_EXCEEDED', $exception->diagnostic->code);
        }
    }

    #[DataProvider('encodings')]
    public function testEncodingNormalizationRetainsContentAndUtf8SourcePositions(string $encoding): void
    {
        $source = "\u{feff}name: \u{1f680}\r\nnext: caf\u{e9}\r";
        $document = Yaml::parseDocument(mb_convert_encoding($source, $encoding, 'UTF-8'));
        $document->throwIfInvalid();

        $this->assertSame("\u{1f680}", $document->value->get('name')->value);
        $this->assertSame("caf\u{e9}", $document->value->get('next')->value);
        $position = $document->positionAt(strpos($source, "\r\n"));
        $this->assertSame(1, $position->line);
        $this->assertSame(9, $position->column);
        $this->assertSame(10, $position->utf16Column);
        $this->assertSame(strlen($source), $document->range[2]);
    }

    /**
     * Supply the supported BOM-identified encodings.
     */
    public static function encodings(): array
    {
        return [['UTF-8'], ['UTF-16BE'], ['UTF-16LE'], ['UTF-32BE'], ['UTF-32LE']];
    }

    public function testMalformedEncodingIsAHardFailureThroughBothDocumentApis(): void
    {
        foreach (['parseDocument', 'parseDocuments'] as $method) {
            try {
                Yaml::{$method}("\xff");
                $this->fail('Malformed encoding was accepted.');
            } catch (ParseException $exception) {
                $this->assertSame('INVALID_ENCODING', $exception->diagnostic->code);
                $this->assertNull($exception->diagnostic->range);
            }
        }
    }

    public function testRecoveringApisRetainInvalidNodesAndReportTheirLocations(): void
    {
        $source = "title: 'unterminated\n";
        $document = Yaml::parseDocument($source);

        $this->assertSame('unterminated ', $document->value->get('title')->value);
        $this->assertSame('MISSING_CHAR', $document->errors[0]->code);
        $this->assertSame([strlen($source), strlen($source)], $document->errors[0]->range);
        $this->assertSame(2, $document->errors[0]->position->line);
        $this->expectException(ParseException::class);
        $document->throwIfInvalid();
    }

    public function testOptionsAndSchemasCanBeReusedAfterAHardFailure(): void
    {
        $schema = Schema::core();
        $options = new ParseOptions(schema: $schema, maxDepth: 2, maxNodes: 3);

        foreach (['parseDocument', 'parseDocuments'] as $method) {
            try {
                Yaml::{$method}('[[value]]', $options);
                $this->fail('The node depth limit was bypassed.');
            } catch (ParseException $exception) {
                $this->assertSame('DEPTH_LIMIT_EXCEEDED', $exception->diagnostic->code);
            }
        }

        $document = Yaml::parseDocument('%YAML 1.1' . "\n--- yes", $options);
        $document->throwIfInvalid();
        $this->assertSame($schema, $document->schema);
        $this->assertSame('yes', $document->value->value);
        $this->assertSame(Version::Yaml11, $document->directives->version);
        $this->assertSame(Version::Yaml12, Yaml::parseDocument('yes', $options)->directives->version);
    }

    public function testSourceTokensAreRetainedOnlyWhenRequested(): void
    {
        $source = "key: 'value'\n";
        $ordinary = Yaml::parseDocument($source);
        $retained = Yaml::parseDocument($source, new ParseOptions(keepSourceTokens: true));

        $this->assertNull($ordinary->value->sourceToken);
        $this->assertNull($ordinary->value->get('key')->sourceToken);
        $this->assertSame($source, $retained->value->sourceToken->toSource());
        $this->assertSame("'value'\n", $retained->value->get('key')->sourceToken->toSource());
    }
}
