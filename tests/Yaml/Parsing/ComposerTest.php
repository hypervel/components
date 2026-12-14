<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\DocumentStream;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\Composer;
use Hypervel\Yaml\Parsing\Lexer;
use Hypervel\Yaml\Parsing\LineCounter;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\StringTag;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function implode;
use function strlen;
use function strpos;

class ComposerTest extends TestCase
{
    public function testDocumentBoundariesRetainCommentsRangesAndTypedValues(): void
    {
        $source = "# before\n\n---\nkey: value\n... # after\n--- [one, two]\n";
        $stream = $this->compose($source);
        $stream->throwIfInvalid();

        $this->assertCount(2, $stream);
        [$first, $second] = $stream->documents;
        $this->assertSame(' before', $first->commentBefore);
        $this->assertSame(' after', $first->comment);
        $this->assertTrue($first->directives->documentStart);
        $this->assertTrue($first->directives->documentEnd);
        $this->assertSame('value', $first->value->get('key')->value);
        $this->assertSame(strpos($source, '--- ['), $first->range[2]);
        $this->assertSame('two', $second->value->get(1)->value);
        $this->assertSame(strlen($source), $second->range[2]);
        $this->assertSame(4, $first->positionAt(strpos($source, 'value'))->line);
    }

    public function testVersionDirectivesControlDefaultsWithoutOverridingAnExplicitSchema(): void
    {
        $source = "%YAML 1.1\n--- yes\n--- yes\n...\n%YAML 1.2\n--- yes\n";
        $stream = $this->compose($source);
        $stream->throwIfInvalid();

        $this->assertSame([true, true, 'yes'], array_map(fn ($document) => $document->value->value, $stream->documents));
        $this->assertSame([Version::Yaml11, Version::Yaml11, Version::Yaml12], array_map(fn ($document) => $document->directives->version, $stream->documents));
        $schema = Schema::core();
        $explicit = $this->compose($source, new ParseOptions(schema: $schema));
        $explicit->throwIfInvalid();
        $this->assertSame(['yes', 'yes', 'yes'], array_map(fn ($document) => $document->value->value, $explicit->documents));
        $this->assertSame($schema, $explicit->documents[0]->schema);
    }

    public function testEmptyAndCommentOnlyStreamsDoNotInventDocuments(): void
    {
        $empty = $this->compose('');
        $comments = $this->compose("# first\n# second\n");

        $this->assertCount(0, $empty);
        $this->assertCount(0, $comments);
        $this->assertSame(' first' . "\n" . ' second', $comments->comment);
        $this->assertSame($comments, $comments->throwIfInvalid());

        foreach ([Schema::core(), Schema::failsafe(), Schema::json()] as $schema) {
            $forced = $this->compose('', new ParseOptions(schema: $schema), true);
            $forced->throwIfInvalid();
            $this->assertCount(1, $forced);
            $this->assertNull($forced->documents[0]->value->value);
            $this->assertSame('tag:yaml.org,2002:null', $forced->documents[0]->value->definition->name());
        }
    }

    public function testUnexpectedTokenBelongsToTheDocumentBeingParsed(): void
    {
        [$first, $second] = $this->compose("first\n---\n]\n")->documents;

        $this->assertSame('first', $first->throwIfInvalid()->toNative());
        $this->assertSame(['UNEXPECTED_TOKEN'], array_column($second->errors, 'code'));

        [$first, $second] = $this->compose("[one]]\n---\ntwo\n")->documents;
        $this->assertSame(['UNEXPECTED_TOKEN'], array_column($first->errors, 'code'));
        $this->assertSame([5, 6], $first->errors[0]->range);
        $this->assertSame('two', $second->throwIfInvalid()->toNative());
    }

    public function testMalformedSuffixesBelongToAnOpenDocumentOrTheStream(): void
    {
        $stream = $this->compose("... ]\n---\nfirst\n... ]\n... ]\n---\ngood\n");
        [$first, $second] = $stream->documents;

        $this->assertSame([1, 5], array_map(fn ($error) => $error->position->line, $stream->errors));
        $this->assertSame([4], array_map(fn ($error) => $error->position->line, $first->errors));
        $this->assertSame('good', $second->throwIfInvalid()->toNative());
    }

    public function testTrailingDirectivesRemainAnInvalidStreamRatherThanDecoratingThePreviousDocument(): void
    {
        $stream = $this->compose("value\n...\n%YAML 1.2\n# awaiting document\n");

        $this->assertCount(1, $stream);
        $this->assertSame([], $stream->documents[0]->errors);
        $this->assertSame(' awaiting document', $stream->comment);
        $this->assertSame('MISSING_CHAR', $stream->errors[0]->code);
        $this->assertSame(5, $stream->errors[0]->position->line);
        $this->expectException(ParseException::class);
        $stream->throwIfInvalid();
    }

    public function testDirectiveOnlyInputFailsWithAndWithoutAForcedDocument(): void
    {
        $stream = $this->compose("%YAML 1.2\n");
        $forced = $this->compose("%YAML 1.2\n", forceDocument: true);

        $this->assertCount(0, $stream);
        $this->assertSame('MISSING_CHAR', $stream->errors[0]->code);
        $this->assertCount(1, $forced);
        $this->assertSame('MISSING_CHAR', $forced->documents[0]->errors[0]->code);
        $this->assertNull($forced->documents[0]->value->value);
    }

    public function testFinalizationAddsAliasErrorsWithoutRepeatingDirectErrors(): void
    {
        $stream = $this->compose('{key: one, key: two, ref: *missing}');

        $this->assertSame(['DUPLICATE_KEY', 'BAD_ALIAS'], array_column($stream->documents[0]->errors, 'code'));
        $set = $this->compose('[!!set {key: wrong}, &known value, *known]');
        $this->assertSame(['TAG_RESOLVE_FAILED'], array_column($set->documents[0]->errors, 'code'));

        $source = '[&row {key: first}, !!omap [{key: first}, {key: second}, *row]]';
        $ordered = $this->compose($source)->documents[0];
        $this->assertSame(['DUPLICATE_KEY', 'DUPLICATE_KEY'], array_column($ordered->errors, 'code'));
        $this->assertSame(strpos($source, '*row'), $ordered->errors[1]->range[0]);
    }

    public function testAliasExpandedComparisonLimitsAreHardParseFailures(): void
    {
        $entries = ['&a0 [value]', '&b0 [value]'];

        for ($index = 1; $index <= 5; ++$index) {
            $previous = $index - 1;
            $entries[] = "&a{$index} [*a{$previous}]";
            $entries[] = "&b{$index} [*b{$previous}]";
        }

        $entries[] = '{? *a5 : one, ? *b5 : two}';

        try {
            $this->compose('[' . implode(', ', $entries) . ']', new ParseOptions(maxDepth: 4));
            $this->fail('The alias-expanded comparison was not bounded.');
        } catch (ParseException $exception) {
            $this->assertSame('DEPTH_LIMIT_EXCEEDED', $exception->diagnostic->code);
            $this->assertNotNull($exception->diagnostic->position);
        }
    }

    public function testApplicationOverflowExceptionsAreNotRelabeledAsDepthFailures(): void
    {
        $failure = new OverflowException('Application key overflow.');
        $schema = Schema::core()->withTags([new OverflowingComposedKeyTag($failure)]);

        try {
            $this->compose('[&key !overflow key, {*key : value}]', new ParseOptions(schema: $schema));
            $this->fail('The application exception was swallowed.');
        } catch (OverflowException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    #[DataProvider('legacyBreaks')]
    public function testLegacyLineBreakWarningsDoNotChangeValuesOrApplyToEscapes(string $character, string $escape): void
    {
        $source = '%YAML 1.1' . "\n--- \"before{$character}after{$character}\"\n";
        $document = $this->compose($source)->documents[0];

        $this->assertSame([], $document->errors);
        $this->assertSame("before{$character}after{$character}", $document->value->value);
        $this->assertCount(1, $document->warnings);
        $this->assertSame(strpos($source, $character), $document->warnings[0]->range[0]);
        $escaped = $this->compose("%YAML 1.1\n--- \"{$escape}\"\n")->documents[0];
        $this->assertSame($character, $escaped->value->value);
        $this->assertSame([], $escaped->warnings);
        $core = $this->compose('"' . $character . '"')->documents[0];
        $this->assertSame([], $core->warnings);
    }

    /**
     * Supply characters whose line-break treatment changed after YAML 1.1.
     */
    public static function legacyBreaks(): array
    {
        return [["\u{85}", '\N'], ["\u{2028}", '\L'], ["\u{2029}", '\P']];
    }

    public function testNodeLimitsAreCumulativeAcrossDocumentsAndIncludeForcedNull(): void
    {
        $this->assertCount(2, $this->compose("--- one\n--- two", new ParseOptions(maxNodes: 2)));
        $this->assertCount(0, $this->compose('', new ParseOptions(maxNodes: 0)));

        try {
            $this->compose('', new ParseOptions(maxNodes: 0), true);
            $this->fail('The synthesized null root bypassed the node limit.');
        } catch (ParseException $exception) {
            $this->assertSame('NODE_LIMIT_EXCEEDED', $exception->diagnostic->code);
        }

        $this->expectException(ParseException::class);
        $this->compose("--- one\n--- two", new ParseOptions(maxNodes: 1));
    }

    /**
     * Drive ordinary composition without retaining the CST generator's last document.
     */
    private function compose(string $source, ?ParseOptions $options = null, bool $forceDocument = false): DocumentStream
    {
        $options ??= new ParseOptions;
        $lines = new LineCounter;
        $parser = new Parser($lines->addNewLine(...), $options->maxDepth, $options->maxNodes);
        $composer = new Composer($source, $lines, $options);

        foreach (Lexer::lex($source) as $lexeme) {
            foreach ($parser->next($lexeme) as $token) {
                $composer->next($token);
            }
            unset($token);
        }

        foreach ($parser->end() as $token) {
            $composer->next($token);
        }
        unset($token);

        return $composer->end($forceDocument);
    }
}

class OverflowingComposedKeyTag extends StringTag
{
    /**
     * Keep the exact application exception available for an identity assertion.
     */
    public function __construct(private readonly OverflowException $failure)
    {
    }

    /**
     * Select this definition only through its explicit tag.
     */
    public function name(): string
    {
        return '!overflow';
    }

    /**
     * Fail when alias-aware validation first uses the scalar as a mapping key.
     */
    public function canonicalKey(mixed $value): string
    {
        throw $this->failure;
    }
}
