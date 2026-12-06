<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\DocumentStream;
use Hypervel\Yaml\Enums\CollectionStyle;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Yaml;

use function array_fill;
use function array_map;
use function iterator_to_array;
use function substr_count;

class DocumentStreamTest extends TestCase
{
    public function testEmissionSeparatesDocumentsWithoutChangingTheirMetadata(): void
    {
        $first = Document::from('one');
        $second = Document::from('two');
        $stream = new DocumentStream([$first, $second]);

        $this->assertSame("one\n---\ntwo\n", $stream->toYaml());
        $this->assertSame(['one', 'two'], array_map(fn ($document) => $document->toNative(), Yaml::parseDocuments($stream->toYaml())->documents));
        $this->assertNull($second->directives->documentStart);
        $this->assertFalse($first->directives->documentEnd);
    }

    public function testEmissionPreservesVersionsAcrossConstructedDocuments(): void
    {
        $versions = [Version::Yaml11, Version::Yaml11, Version::Yaml12, Version::Yaml11];
        $documents = array_map(fn ($version) => Document::from(['enabled' => true, 'name' => 'yes'], new CreateOptions(version: $version)), $versions);
        $stream = new DocumentStream($documents);
        $output = $stream->toYaml();
        $parsed = Yaml::parseDocuments($output)->throwIfInvalid();

        $this->assertSame($versions, array_map(fn ($document) => $document->directives->version, $parsed->documents));
        $this->assertSame(array_fill(0, 4, ['enabled' => true, 'name' => 'yes']), array_map(fn ($document) => $document->toNative(), $parsed->documents));
        $this->assertSame(3, substr_count($output, '%YAML 1.1'));
        $this->assertSame(1, substr_count($output, '%YAML 1.2'));

        foreach ($documents as $document) {
            $this->assertFalse($document->directives->explicitVersion);
            $this->assertFalse($document->directives->documentEnd);
        }
    }

    public function testFollowingDirectiveHeadersCannotBecomePlainScalarContent(): void
    {
        $first = Document::from('one');
        $second = Yaml::parseDocument("%TAG !app! tag:example:\n--- !app!value two\n");
        $second->commentBefore = ' Second document';
        $stream = new DocumentStream([$first, $second]);
        $output = $stream->toYaml();
        $parsed = Yaml::parseDocuments($output)->throwIfInvalid();

        $this->assertStringContainsString("one\n...\n# Second document", $output);
        $this->assertSame('one', $parsed->documents[0]->value->value);
        $this->assertSame('tag:example:value', $parsed->documents[1]->value->tag);
        $this->assertSame('two', $parsed->documents[1]->value->value);

        $first->directives->documentEnd = true;
        $this->assertSame($output, $stream->toYaml());
        $this->assertSame(1, substr_count($stream->toYaml(), "...\n"));
    }

    public function testLeadingCommentsRemainWithTheirDocumentWithoutADirectiveHeader(): void
    {
        $first = Document::from('one');
        $first->comment = ' End of first';
        $second = Document::from('two');
        $second->commentBefore = ' Second document';
        $stream = new DocumentStream([$first, $second]);
        $output = $stream->toYaml();
        $parsed = Yaml::parseDocuments($output)->throwIfInvalid();

        $this->assertSame(' End of first', $parsed->documents[0]->comment);
        $this->assertSame(' Second document', $parsed->documents[1]->commentBefore);
        $this->assertStringContainsString("...\n# Second document\n---\ntwo\n", $output);
        $this->assertSame(['one', 'two'], array_map(fn ($document) => $document->toNative(), $parsed->documents));
        $this->assertFalse($first->directives->documentEnd);
        $this->assertSame($output, $stream->toYaml(new DumpOptions(directives: false)));

        $first->directives->documentEnd = true;
        $output = $stream->toYaml();
        $parsed = Yaml::parseDocuments($output)->throwIfInvalid();
        $this->assertSame(1, substr_count($output, '...'));
        $this->assertSame(' End of first', $parsed->documents[0]->comment);
        $this->assertSame(' Second document', $parsed->documents[1]->commentBefore);
    }

    public function testYaml11DocumentsDoNotInheritAnotherDocumentsTagHandles(): void
    {
        $first = Yaml::parseDocument("%YAML 1.1\n%TAG ! !domain:\n--- !item one\n");
        $second = Yaml::parseDocument('!item two', new ParseOptions(version: Version::Yaml11));
        $third = Yaml::parseDocument("%YAML 1.1\n%TAG ! !other:\n--- !item three\n");
        $stream = new DocumentStream([$first, $second, $third]);
        $parsed = Yaml::parseDocuments($stream->toYaml())->throwIfInvalid();

        $this->assertSame(['!domain:item', '!item', '!other:item'], array_map(fn ($document) => $document->value->tag, $parsed->documents));
        $this->assertFalse($second->directives->explicitVersion);
        $this->assertSame('!', $second->directives->tags['!']);
    }

    public function testAnEmptyNullSpellingRetainsTheFirstDocument(): void
    {
        $options = new DumpOptions(nullString: '');
        $stream = new DocumentStream([Document::from(null)]);
        $single = Yaml::parseDocuments($stream->toYaml($options))->throwIfInvalid();
        $this->assertCount(1, $single);
        $this->assertNull($single->documents[0]->toNative());

        $stream->documents[] = Document::from('next');
        $multiple = Yaml::parseDocuments($stream->toYaml($options))->throwIfInvalid();
        $this->assertSame([null, 'next'], array_map(fn ($document) => $document->toNative(), $multiple->documents));
    }

    public function testEmptyAndCommentOnlyStreamsDoNotCreateNullDocuments(): void
    {
        $this->assertSame('', (new DocumentStream)->toYaml());
        $stream = Yaml::parseDocuments("# No documents\n# Yet\n");
        $output = $stream->toYaml();
        $parsed = Yaml::parseDocuments($output)->throwIfInvalid();

        $this->assertSame("# No documents\n# Yet\n", $output);
        $this->assertCount(0, $parsed);
        $this->assertSame($stream->comment, $parsed->comment);
    }

    public function testTrailingStreamCommentsStayOutsideTheLastDocument(): void
    {
        $document = Document::from("script\n\n");
        $stream = new DocumentStream([$document]);
        $stream->comment = ' End of stream';
        $output = $stream->toYaml();
        $parsed = Yaml::parseDocuments($output)->throwIfInvalid();

        $this->assertSame("script\n\n", $parsed->documents[0]->toNative());
        $this->assertNull($parsed->documents[0]->comment);
        $this->assertSame($stream->comment, $parsed->comment);
        $this->assertStringEndsWith("...\n# End of stream\n", $output);
        $document->directives->documentEnd = true;
        $this->assertSame($output, $stream->toYaml());
    }

    public function testDocumentsShareFormattingButNotAnchorState(): void
    {
        $stream = Yaml::parseDocuments("first: &same [one]\ncopy: *same\n---\nsecond: &same [two]\ncopy: *same\n");
        $stream->comment = ' End';
        $options = new DumpOptions(collectionStyle: CollectionStyle::Flow, commentFormatter: fn ($comment) => '# Formatted:' . $comment);
        $output = $stream->toYaml($options);
        $parsed = Yaml::parseDocuments($output)->throwIfInvalid();

        $this->assertStringStartsWith('{ first:', $output);
        $this->assertStringEndsWith("# Formatted: End\n", $output);
        $this->assertSame(['one'], $parsed->documents[0]->toNative()['copy']);
        $this->assertSame(['two'], $parsed->documents[1]->toNative()['copy']);
        $this->assertSame($output, $stream->toYaml($options));

        $empty = new DocumentStream;
        $empty->comment = ' Empty';
        $this->assertSame("# Formatted: Empty\n", $empty->toYaml($options));
    }

    public function testSuppressedDirectivesRetainSeparatorsAndRejectRequiredVersions(): void
    {
        $stream = new DocumentStream([Document::from('one'), Document::from('two')]);
        $options = new DumpOptions(directives: false);
        $this->assertSame("one\n---\ntwo\n", $stream->toYaml($options));

        $legacy = Document::from(true, new CreateOptions(version: Version::Yaml11));

        foreach ([[$legacy], [$stream->documents[0], $legacy]] as $documents) {
            try {
                (new DocumentStream($documents))->toYaml($options);
                $this->fail('Expected suppression of a required version to fail.');
            } catch (DumpException $exception) {
                $this->assertStringContainsString('version directive', $exception->getMessage());
            }
        }
    }

    public function testEmissionRejectsStreamAndDocumentErrorsBeforeFormatting(): void
    {
        $diagnostic = new Diagnostic('INVALID_VALUE', 'Invalid stream.');

        foreach ([true, false] as $streamError) {
            $document = Document::from('value');
            $stream = new DocumentStream([$document]);
            $invalid = $streamError ? $stream : $document;
            $invalid->errors[] = $diagnostic;

            try {
                $stream->toYaml();
                $this->fail('Expected the invalid stream to fail.');
            } catch (ParseException $exception) {
                $this->assertSame($diagnostic, $exception->diagnostic);
            }
        }
    }

    public function testDocumentsRemainOrderedAndInvalidDocumentsCannotBeConsumedAsAValidStream(): void
    {
        $first = Document::from('first');
        $second = Document::from('second');
        $stream = new DocumentStream([$first, $second]);

        $this->assertCount(2, $stream);
        $this->assertSame([$first, $second], iterator_to_array($stream));
        $this->assertSame($stream, $stream->throwIfInvalid());
        $diagnostic = new Diagnostic('INVALID_VALUE', 'Invalid second document.');
        $second->addDiagnostic($diagnostic);

        try {
            $stream->throwIfInvalid();
            $this->fail('The invalid second document was ignored.');
        } catch (ParseException $exception) {
            $this->assertSame($diagnostic, $exception->diagnostic);
        }
    }

    public function testAnEmptyStreamCanStillContainErrorsAndComments(): void
    {
        $stream = new DocumentStream;
        $stream->comment = 'No document follows.';
        $diagnostic = new Diagnostic('BAD_DIRECTIVE', 'The directive has no document.');
        $stream->errors[] = $diagnostic;

        $this->assertCount(0, $stream);
        $this->assertSame([], iterator_to_array($stream));
        $this->assertSame('No document follows.', $stream->comment);

        try {
            $stream->throwIfInvalid();
            $this->fail('The empty stream error was ignored.');
        } catch (ParseException $exception) {
            $this->assertSame($diagnostic, $exception->diagnostic);
        }
    }
}
