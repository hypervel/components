<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Nodes;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Nodes\ConversionContext;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_slice;
use function implode;

class ConversionLimitsTest extends TestCase
{
    #[DataProvider('objectConversionLimits')]
    public function testObjectModeRetainsExpansionCycleAndDepthLimits(string $source, ConversionOptions $options, string $exception, string $message): void
    {
        $document = Yaml::parseDocument($source);
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        $document->toNative($options);
    }

    /**
     * Keep graph safeguards independent of the converted-value memo table.
     */
    public static function objectConversionLimits(): iterable
    {
        yield 'alias expansion' => ['[&map {}, *map]', new ConversionOptions(maxAliasCount: 1, associative: false), ConversionException::class, 'alias expansion count'];
        yield 'cycle with unlimited aliases' => ['&map { child: *map }', new ConversionOptions(maxAliasCount: -1, associative: false), ConversionException::class, 'cyclic YAML graph'];
        yield 'depth without aliases' => ['{ child: {} }', new ConversionOptions(maxDepth: 1, associative: false), DepthLimitException::class, 'depth'];
        yield 'deeper alias occurrence' => ['[&map { child: {} }, [*map]]', new ConversionOptions(maxDepth: 3, associative: false), DepthLimitException::class, 'depth'];
    }

    #[DataProvider('expansionLimits')]
    public function testChecksTheCompleteNestedExpansionBeforeProjection(string $source, int $limit, bool $accepted): void
    {
        $document = Yaml::parseDocument($source);
        $document->throwIfInvalid();

        if (! $accepted) {
            $this->expectException(ConversionException::class);
            $this->expectExceptionMessage('alias expansion count');
        }

        $context = new ConversionContext($document, new ConversionOptions(maxAliasCount: $limit));
        $this->assertSame($document, $context->document);
    }

    /**
     * Retain upstream's nested-reference boundaries and cover mapping children.
     */
    public static function expansionLimits(): iterable
    {
        $rows = [
            'a: &a [lol, lol, lol, lol, lol, lol, lol, lol, lol]',
            'b: &b [*a, *a, *a, *a, *a, *a, *a, *a, *a]',
            'c: &c [*b, *b, *b, *b]',
            'd: &d [*c, *c]',
            'e: [*d]',
        ];

        foreach ([0, 1] as $limit) {
            yield "unused anchor at {$limit}" => [$rows[0], $limit, true];
            yield "first alias at {$limit}" => [$rows[0] . "\nb: *a", $limit, false];
        }

        foreach ([10, 50, 150, 300] as $index => $limit) {
            $source = implode("\n", array_slice($rows, 0, $index + 2));
            yield "boundary {$limit}" => [$source, $limit, true];
            yield "below {$limit}" => [$source, $limit - 1, false];
        }

        yield 'disabled count' => [implode("\n", $rows), -1, true];
        yield 'mapping children boundary' => ["a: &a value\nb: &b { one: *a, two: *a }\nc: *b", 6, true];
        yield 'mapping children below boundary' => ["a: &a value\nb: &b { one: *a, two: *a }\nc: *b", 5, false];
        yield 'mapping key reference' => ["a: &a key\nb: { *a : value }", 1, false];
        yield 'retained pair row' => ['!!pairs [ &row { name: value }, *row ]', 1, false];
        yield 'set null reference' => ["a: &a null\nb: !!set { name: *a }", 1, false];
        yield 'independent anchors are not a total quota' => ["a: &a one\nb: &b two\nc: *a\nd: *b", 2, true];
    }

    public function testLaterReferencesCannotLeaveAnEarlierFactorStale(): void
    {
        foreach ([
            "a: &a value\nb: &b [*a]\nc: *b\nd: [*a, *a]",
            "a: &a value\nb: &b [*a]\nd: [*a, *a]\nc: *b",
        ] as $source) {
            $document = Yaml::parseDocument($source);
            new ConversionContext($document, new ConversionOptions(maxAliasCount: 8));

            try {
                new ConversionContext($document, new ConversionOptions(maxAliasCount: 7));
            } catch (ConversionException $exception) {
                $this->assertStringContainsString('alias expansion count', $exception->getMessage());

                continue;
            }

            $this->fail('A later reference escaped the nested factor.');
        }
    }

    public function testOverriddenMergeValuesStillCountTheirReferences(): void
    {
        $document = Yaml::parseDocument(
            "value: &value default\nconfig:\n  <<: { setting: *value }\n  setting: local\n",
            new ParseOptions(schema: Schema::core()->withMergeKeys()),
        );
        $document->throwIfInvalid();
        $this->expectException(ConversionException::class);
        $this->expectExceptionMessage('alias expansion count');

        new ConversionContext($document, new ConversionOptions(maxAliasCount: 1));
    }

    #[DataProvider('cycleLimits')]
    public function testDisablingTheAliasCountDoesNotPermitCycles(int $limit, bool $direct): void
    {
        if ($direct) {
            $root = new Sequence(Schema::core());
            $root->push($root);
            $document = new Document($root, $root->schema);
        } else {
            $document = Yaml::parseDocument('&root [*root]');
        }

        $document->throwIfInvalid();
        $this->expectException(ConversionException::class);
        $this->expectExceptionMessage('cyclic YAML graph');

        new ConversionContext($document, new ConversionOptions(maxAliasCount: $limit));
    }

    /**
     * Exercise both graph cycle forms with enabled and disabled count limits.
     */
    public static function cycleLimits(): array
    {
        return [[100, false], [-1, false], [100, true], [-1, true]];
    }

    public function testReusingATargetAtGreaterDepthStillChecksItsWholeHeight(): void
    {
        $document = Yaml::parseDocument("a: &a [[value]]\nb: [[*a]]");
        new ConversionContext($document, new ConversionOptions(maxAliasCount: -1, maxDepth: 6));
        $this->expectException(DepthLimitException::class);

        new ConversionContext($document, new ConversionOptions(maxAliasCount: -1, maxDepth: 5));
    }

    public function testCountsAreRebuiltAfterDocumentEditsAndFailedConversions(): void
    {
        $document = Yaml::parseDocument('[ &value one, *value, *value ]');
        $options = new ConversionOptions(maxAliasCount: 2);

        try {
            new ConversionContext($document, $options);
        } catch (ConversionException $exception) {
            $this->assertStringContainsString('alias expansion count', $exception->getMessage());
            $document->value->forget(2);
            $context = new ConversionContext($document, $options);
            $this->assertSame($document, $context->document);

            return;
        }

        $this->fail('The initial reference limit was not enforced.');
    }
}
