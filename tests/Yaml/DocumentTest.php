<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Error;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Parsing\LineCounter;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Yaml;
use LogicException;

class DocumentTest extends TestCase
{
    public function testNativeCreationUsesOneConfiguredGraph(): void
    {
        $shared = (object) ['key' => 'value'];
        $schema = Schema::core();
        $document = Document::from([$shared, $shared], new CreateOptions(version: Version::Yaml11, schema: $schema));

        $this->assertSame($schema, $document->schema);
        $this->assertSame(Version::Yaml11, $document->directives->version);
        $this->assertSame('value', $document->value->get(0)->get('key')->value);
        $this->assertInstanceOf(Alias::class, $document->value->get(1));
        $this->assertSame($document->value->get(0)->anchor, $document->value->get(1)->name);
        $this->assertSame($document, $document->throwIfInvalid());
    }

    public function testCopiesSeparateOwnedStateWithoutCloningSharedConfiguration(): void
    {
        $document = Document::from(['key' => 'value']);
        $document->commentBefore = 'Before';
        $document->comment = 'After';
        $document->range = [0, 10, 11];
        $document->directives->documentEnd = true;
        $warning = new Diagnostic('CUSTOM_WARNING', 'Inspect this value.', severity: Severity::Warning);
        $document->addDiagnostic($warning);
        $copy = $document->copy();
        $copy->value->set('key', 'changed');
        $copy->directives->documentEnd = false;
        $copy->range[0] = 1;
        $copy->warnings = [];

        $this->assertSame('value', $document->value->get('key')->value);
        $this->assertSame('changed', $copy->value->get('key')->value);
        $this->assertSame($document->schema, $copy->schema);
        $this->assertTrue($document->directives->documentEnd);
        $this->assertSame([0, 10, 11], $document->range);
        $this->assertSame([$warning], $document->warnings);
        $this->assertSame('Before', $copy->commentBefore);
        $this->assertSame('After', $copy->comment);
    }

    public function testNodeCreationReservesAnchorsAcrossTheCompleteDocument(): void
    {
        $document = Yaml::parseDocument("original: &a1 old\nnested: {}\nlater: *a1\n");
        $shared = (object) ['name' => 'new'];
        $node = $document->createNode([$shared, $shared]);
        $document->value->get('nested')->set('items', $node);

        $this->assertSame($document->schema, $node->schema);
        $this->assertSame('a2', $node->get(0)->anchor);
        $this->assertInstanceOf(Alias::class, $node->get(1));
        $this->assertSame('a2', $node->get(1)->name);
        $this->assertSame('old', $document->toNative()['later']);
        $this->assertSame($document->toNative(), Yaml::parse($document->toYaml()));
    }

    public function testPairCreationSharesKeyAndValueReferencesWithoutReusingExistingAnchors(): void
    {
        $document = Yaml::parseDocument("original: &a1 old\nnested: {}\nlater: *a1\n");
        $shared = (object) ['name' => 'key'];
        $pair = $document->createPair($shared, $shared);
        $document->value->get('nested')->setPair($pair);

        $this->assertSame('a2', $pair->key->anchor);
        $this->assertInstanceOf(Alias::class, $pair->value);
        $this->assertSame('a2', $pair->value->name);
        $this->assertSame('old', $document->toNative()['later']);
        $this->assertSame($document->toNative(), Yaml::parse($document->toYaml()));
    }

    public function testNodeCreationCanBuildRecursiveObjectsForExplicitCollectionEdits(): void
    {
        $document = Document::from(['nested' => []]);
        $recursive = (object) [];
        $recursive->self = $recursive;
        $node = $document->createNode($recursive);
        $document->value->get('nested')->push($node);

        $this->assertSame('a1', $node->anchor);
        $this->assertInstanceOf(Alias::class, $node->get('self'));
        $this->assertSame('a1', $node->get('self')->name);
        $this->assertSame([], Yaml::parseDocument($document->toYaml())->errors);
    }

    public function testAliasCreationKeepsExistingNamesAndAvoidsRequestedNameCollisions(): void
    {
        $document = Document::from(['first' => 'one', 'second' => 'two', 'third' => 'three']);
        $first = $document->createAlias($document->get('first'), 'shared');
        $second = $document->createAlias($document->get('second'), 'shared');
        $third = $document->createAlias($document->get('third'));
        $document->set('copies', [$first, $second, $third]);

        $this->assertSame('shared', $first->name);
        $this->assertSame('shared1', $second->name);
        $this->assertSame('a1', $third->name);
        $this->assertSame('shared', $document->createAlias($document->get('first'), 'ignored')->name);
        $this->assertSame(['one', 'two', 'three'], $document->toNative()['copies']);
        $this->assertSame($document->toNative(), Yaml::parse($document->toYaml()));
    }

    public function testDiagnosticPositionsUseTheRetainedSourceAndRemainAvailableOnCopies(): void
    {
        $source = "first\n\u{1f600} value";
        $lines = new LineCounter;
        $lines->addNewLine(6);
        $native = Document::from(null);
        $document = new Document($native->value, $native->schema, source: $source, lineCounter: $lines);
        $document->addDiagnostic(new Diagnostic('CUSTOM_ERROR', 'Invalid value.', [11, 16]));

        $this->assertSame(2, $document->errors[0]->position->line);
        $this->assertSame(3, $document->positionAt(11)->column);
        $this->assertSame(4, $document->copy()->positionAt(11)->utf16Column);

        try {
            $document->throwIfInvalid();
            $this->fail('Expected the first document diagnostic to be thrown.');
        } catch (ParseException $exception) {
            $this->assertSame($document->errors[0], $exception->diagnostic);
        }
    }

    public function testNativeDocumentsHaveNoOriginalSourcePositions(): void
    {
        $this->expectException(LogicException::class);

        Document::from(null)->positionAt(0);
    }

    public function testNativeCloneCannotShareAMutableDocumentGraph(): void
    {
        $document = Document::from(['key' => 'value']);
        $this->expectException(Error::class);

        clone $document;
    }
}
