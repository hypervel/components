<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Cst\Document;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\Directives;
use Hypervel\Yaml\Parsing\NodeProperties;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Parsing\ScalarComposer;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use Hypervel\Yaml\Schema\Tags\UnknownScalarTag;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function iterator_to_array;
use function strlen;

class ScalarComposerTest extends TestCase
{
    #[DataProvider('typedScalars')]
    public function testScalarCompositionSelectsTheEffectiveTagAndFormat(string $source, mixed $value, string $tag, ?string $format): void
    {
        [$node, $diagnostics] = $this->compose($source);

        $this->assertSame([], $diagnostics);
        $this->assertSame($value, $node->value);
        $this->assertSame('tag:yaml.org,2002:' . $tag, $node->definition->name());
        $this->assertSame($format, $node->definition->format());
    }

    /**
     * Supply implicit, quoted and explicitly tagged schema-selection cases.
     */
    public static function typedScalars(): array
    {
        return [
            ['42', 42, 'int', null],
            ['"42"', '42', 'str', null],
            ['true', true, 'bool', null],
            ['null', null, 'null', null],
            ['0xff', 255, 'int', 'HEX'],
            ['!!int 0o17', 15, 'int', 'OCT'],
            ['!!float 1', 1.0, 'float', null],
            ['!!float 1e3', 1000.0, 'float', 'EXP'],
            ['!!str 42', '42', 'str', null],
            ['! 42', '42', 'str', null],
            ['!!binary aGVsbG8=', 'hello', 'binary', null],
        ];
    }

    public function testExactIntegersDoNotPassThroughFloatingPoint(): void
    {
        [$node, $diagnostics] = $this->compose('!!int 18446744073709551615');

        $this->assertSame([], $diagnostics);
        $this->assertInstanceOf(BigInteger::class, $node->value);
        $this->assertSame('18446744073709551615', $node->value->toString());
        $this->assertSame('18446744073709551615', $node->source);
    }

    public function testResolutionFailureRetainsTheExplicitTagButUsesStringEquality(): void
    {
        [$node, $diagnostics] = $this->compose('!!int invalid');

        $this->assertCount(1, $diagnostics);
        $this->assertSame('TAG_RESOLVE_FAILED', $diagnostics[0]->code);
        $this->assertSame(Severity::Error, $diagnostics[0]->severity);
        $this->assertSame([0, 5], $diagnostics[0]->range);
        $this->assertSame('invalid', $node->value);
        $this->assertSame('invalid', $node->source);
        $this->assertSame('tag:yaml.org,2002:int', $node->tag);
        $this->assertSame('tag:yaml.org,2002:str', $node->definition->name());
    }

    public function testUnknownTagsKeepTheirMeaningAndDecodedContentWithAWarning(): void
    {
        [$node, $diagnostics] = $this->compose('!Ref "some\nresource"');

        $this->assertInstanceOf(UnknownScalarTag::class, $node->definition);
        $this->assertSame('!Ref', $node->definition->name());
        $this->assertSame('!Ref', $node->tag);
        $this->assertSame("some\nresource", $node->value);
        $this->assertSame("some\nresource", $node->source);
        $this->assertSame(ScalarStyle::DoubleQuoted, $node->style);
        $this->assertCount(1, $diagnostics);
        $this->assertSame(Severity::Warning, $diagnostics[0]->severity);
    }

    public function testCollectionTagsOnScalarContentAreErrorsRatherThanUnknownTagWarnings(): void
    {
        [$node, $diagnostics] = $this->compose('!!set value');

        $this->assertSame('value', $node->value);
        $this->assertCount(1, $diagnostics);
        $this->assertSame(Severity::Error, $diagnostics[0]->severity);
        $this->assertSame('tag:yaml.org,2002:str', $node->definition->name());
    }

    public function testStringKeysUseDecodedStringsWithoutReapplyingNumericTags(): void
    {
        [$node, $diagnostics] = $this->compose('!!int "0123"', options: new ParseOptions(stringKeys: true), atKey: true);

        $this->assertSame([], $diagnostics);
        $this->assertSame('0123', $node->value);
        $this->assertSame('tag:yaml.org,2002:str', $node->definition->name());
        $this->assertSame('tag:yaml.org,2002:str', $node->tag);
    }

    #[DataProvider('mergeScalars')]
    public function testMergeSelectionRespectsExplicitAndQuotedStringKeys(string $source, string $tag, string $value): void
    {
        [$node, $diagnostics] = $this->compose($source, Schema::core()->withMergeKeys(), atKey: true);

        $this->assertSame([], $diagnostics);
        $this->assertSame('tag:yaml.org,2002:' . $tag, $node->definition->name());
        $this->assertSame($value, $node->value);
    }

    /**
     * Supply literal and semantic merge-key spellings.
     */
    public static function mergeScalars(): array
    {
        return [
            ['<<', 'merge', '<<'],
            ["'<<'", 'str', '<<'],
            ['!!str <<', 'str', '<<'],
            ['! <<', 'str', '<<'],
            ['!!merge other', 'merge', '<<'],
        ];
    }

    public function testStrictJsonScalarsRejectUnknownPlainContentButNotQuotedStrings(): void
    {
        [$plain, $diagnostics] = $this->compose('word', Schema::json());
        [$quoted, $quotedDiagnostics] = $this->compose('"word"', Schema::json());

        $this->assertSame('word', $plain->value);
        $this->assertCount(1, $diagnostics);
        $this->assertSame(Severity::Error, $diagnostics[0]->severity);
        $this->assertSame('word', $quoted->value);
        $this->assertSame([], $quotedDiagnostics);
    }

    public function testCompatibilityWarningsDoNotChangeTheCurrentSchemaValue(): void
    {
        [$node, $diagnostics] = $this->compose('on', Schema::core()->withCompatibility(Schema::yaml11()));

        $this->assertSame('on', $node->value);
        $this->assertCount(1, $diagnostics);
        $this->assertSame(Severity::Warning, $diagnostics[0]->severity);
    }

    public function testScalarSourceRangesAndCommentsSurviveResolution(): void
    {
        $source = "!!float 1.2300 # amount\n";
        [$node, $diagnostics] = $this->compose($source);

        $this->assertSame([], $diagnostics);
        $this->assertSame(1.23, $node->value);
        $this->assertSame('1.2300', $node->source);
        $this->assertSame(4, $node->minFractionDigits);
        $this->assertSame(' amount', $node->comment);
        $this->assertSame([8, 14, strlen($source)], $node->range);
        $this->assertSame(ScalarStyle::Plain, $node->style);
    }

    public function testBlockScalarTextIsResolvedBeforeAnExplicitTag(): void
    {
        [$node, $diagnostics] = $this->compose("!!str |-\n  true\n");

        $this->assertSame([], $diagnostics);
        $this->assertSame('true', $node->value);
        $this->assertSame('true', $node->source);
        $this->assertSame(ScalarStyle::Literal, $node->style);
    }

    public function testCustomResolutionRetainsTheReturnedSubclassWithoutCallingNativeValidation(): void
    {
        $definition = new ComposedDomainTag;
        $schema = Schema::core()->withTags([$definition]);
        [$node, $diagnostics] = $this->compose('!domain text', $schema);

        $this->assertSame([], $diagnostics);
        $this->assertInstanceOf(ComposedDomainScalar::class, $node);
        $this->assertSame($definition, $node->definition);
        $this->assertSame($schema, $node->schema);
        $this->assertSame('from resolver', $node->comment);
        $this->assertSame('text', $node->source);
        $this->assertSame('!domain', $node->tag);
    }

    public function testApplicationResolverExceptionsPropagateUnchanged(): void
    {
        $error = new RuntimeException('Application failure');
        $definition = new ComposedDomainTag($error);

        try {
            $this->compose('!domain text', Schema::core()->withTags([$definition]));
            $this->fail('Expected the application exception to propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame($error, $caught);
        }
    }

    public function testLowLevelCompositionWithoutADiagnosticHandlerThrowsParseErrors(): void
    {
        $document = iterator_to_array((new Parser)->parse('!!int bad'))[0];
        $properties = NodeProperties::resolve($document->start, TokenType::DocumentStart, $document->value, 0);
        $this->expectException(ParseException::class);

        (new ScalarComposer(Schema::core(), new Directives))->compose($document->value, $properties->tag);
    }

    /**
     * Compose a scalar from the real syntax parser while collecting its diagnostics.
     *
     * @return array{scalar, list<Diagnostic>}
     */
    private function compose(string $source, ?Schema $schema = null, ?ParseOptions $options = null, bool $atKey = false): array
    {
        $document = iterator_to_array((new Parser)->parse($source))[0];
        $this->assertInstanceOf(Document::class, $document);
        $properties = NodeProperties::resolve($document->start, TokenType::DocumentStart, $document->value, 0);
        $diagnostics = [];
        $composer = new ScalarComposer(
            $schema ?? Schema::core(),
            new Directives($options?->version ?? Version::Yaml12),
            $options ?? new ParseOptions,
            function (Diagnostic $diagnostic) use (&$diagnostics) {
                $diagnostics[] = $diagnostic;
            },
        );

        return [$composer->compose($document->value, $properties->tag, $atKey, atRoot: true), $diagnostics];
    }
}

class ComposedDomainScalar extends Scalar
{
}

class ComposedDomainTag extends ScalarTag
{
    /**
     * Optionally raise an application-owned exception from the test resolver.
     */
    public function __construct(private readonly ?RuntimeException $error = null)
    {
    }

    /**
     * Return the custom tag name.
     */
    public function name(): string
    {
        return '!domain';
    }

    /**
     * Produce a custom node with resolver-owned metadata.
     */
    public function resolve(string $value, ParseContext $context): ComposedDomainScalar
    {
        if ($this->error !== null) {
            throw $this->error;
        }

        $node = new ComposedDomainScalar($value, $this, $context->schema);
        $node->comment = 'from resolver';

        return $node;
    }

    /**
     * Fail if parsed data is sent through the programmatic creation validator.
     */
    public function validate(mixed $value): void
    {
        throw new RuntimeException('Parsing must not repeat native validation.');
    }
}
