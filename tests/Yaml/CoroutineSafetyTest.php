<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Generator;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Frontmatter;
use Hypervel\Yaml\Frontmatter\Delimiters;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\Lexer;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\StringTag;
use Hypervel\Yaml\Serialization\StringifyContext;
use Hypervel\Yaml\Yaml;

use function array_map;
use function Hypervel\Coroutine\parallel;
use function is_string;
use function iterator_to_array;
use function str_ends_with;
use function usleep;

class CoroutineSafetyTest extends TestCase
{
    public function testSharedSchemaResolversKeepValuesAndDiagnosticsSeparate(): void
    {
        $options = new ParseOptions(schema: Schema::core()->withTags([new YieldingYamlStringTag]));
        [$valid, $invalid, $warning] = parallel([
            fn () => Yaml::parseDocument('!pause first', $options),
            fn () => Yaml::parseDocument('!pause invalid', $options),
            fn () => Yaml::parseDocument('!pause warning', $options),
        ]);

        $this->assertSame('first', $valid->toNative());
        $this->assertSame([], $valid->errors);
        $this->assertSame([], $valid->warnings);
        $this->assertCount(1, $invalid->errors);
        $this->assertSame('Rejected invalid value.', $invalid->errors[0]->message);
        $this->assertSame([], $invalid->warnings);
        $this->assertSame([], $warning->errors);
        $this->assertCount(1, $warning->warnings);
        $this->assertSame('Review warning value.', $warning->warnings[0]->message);
    }

    public function testResolversCanReenterParsingWithTheSameSchema(): void
    {
        $options = new ParseOptions(schema: Schema::core()->withTags([new YieldingYamlStringTag]));
        $this->assertSame(['outer(inner)', 'tail'], Yaml::parse('[!pause outer, !pause tail]', $options));
    }

    public function testNativeIteratorsKeepObjectIdentityStateInsideTheirConstruction(): void
    {
        $options = new CreateOptions;
        [$first, $second] = parallel([
            fn () => Document::from($this->sharedValues('first'), $options),
            fn () => Document::from($this->sharedValues('second'), $options),
        ]);

        $this->assertSame([['name' => 'first'], ['name' => 'first']], $first->toNative());
        $this->assertSame([['name' => 'second'], ['name' => 'second']], $second->toNative());
        $this->assertSame('a1', $first->get([0])->anchor);
        $this->assertSame('a1', $first->get([1])->name);
        $this->assertSame('a1', $second->get([0])->anchor);
        $this->assertSame('a1', $second->get([1])->name);
    }

    public function testSharedReviverOptionsDoNotMixConvertedOccurrences(): void
    {
        $options = new ConversionOptions(reviver: static function ($key, $value) {
            usleep(1000);

            return is_string($value) ? $value . '!' : $value;
        });
        [$first, $second] = parallel([
            fn () => Yaml::parse('[&same [first], *same]', conversion: $options),
            fn () => Yaml::parse('[&same [second], *same]', conversion: $options),
        ]);

        $this->assertSame([['first!'], ['first!']], $first);
        $this->assertSame([['second!'], ['second!']], $second);
    }

    public function testObjectConversionsKeepMutableAliasOccurrencesSeparateAcrossCoroutines(): void
    {
        $options = new ConversionOptions(
            reviver: static function ($key, $value) {
                usleep(1000);

                return is_string($value) ? $value . '!' : $value;
            },
            associative: false,
        );
        [$first, $second] = parallel([
            fn () => Yaml::parse('[&same {name: first}, *same]', conversion: $options),
            fn () => Yaml::parse('[&same {name: second}, *same]', conversion: $options),
        ]);

        $this->assertSame(['first!', 'first!', 'second!', 'second!'], array_map(fn ($value) => $value->name, [...$first, ...$second]));
        $this->assertNotSame($first[0], $first[1]);
        $this->assertNotSame($second[0], $second[1]);
    }

    public function testYieldingSerializersKeepAnchorOwnershipAndFailuresSeparate(): void
    {
        $parse = new ParseOptions(schema: Schema::core()->withTags([new YieldingYamlStringTag]));
        $options = new DumpOptions;
        $first = Yaml::parseDocument('[&same !pause first, *same]', $parse);
        $second = Yaml::parseDocument('[&same !pause second, *same]', $parse);
        [$firstYaml, $secondYaml] = parallel([
            fn () => $first->toYaml($options),
            fn () => $second->toYaml($options),
        ]);

        $this->assertSame(['first', 'first'], Yaml::parse($firstYaml, $parse));
        $this->assertSame(['second', 'second'], Yaml::parse($secondYaml, $parse));

        $reordered = Yaml::parseDocument('z: &same !pause target' . "\na: *same", $parse);
        [$valid, $failure] = parallel([
            fn () => $first->toYaml($options),
            static function () use ($reordered) {
                try {
                    return $reordered->toYaml(new DumpOptions(sortMapEntries: true));
                } catch (DumpException $exception) {
                    return $exception;
                }
            },
        ]);

        $this->assertInstanceOf(DumpException::class, $failure);
        $this->assertSame(['first', 'first'], Yaml::parse($valid, $parse));
    }

    public function testConcurrentVisitorEditsKeepTheirAncestryAndReplacementOwners(): void
    {
        $visitor = static function ($key, $node, $path) {
            usleep(1000);

            if ($key === 'key' && $node instanceof Scalar && $node->value === 'old') {
                return $path[0]->createNode('new');
            }

            if ($key === 'value' && $node instanceof Scalar && ! str_ends_with($node->value, '!')) {
                return $path[0]->createNode($node->value . '!');
            }

            return null;
        };
        [$first, $second] = parallel([
            fn () => Document::from(['old' => 'first'])->visit($visitor)->toNative(),
            fn () => Document::from(['old' => 'second'])->visit($visitor)->toNative(),
        ]);

        $this->assertSame(['new' => 'first!'], $first);
        $this->assertSame(['new' => 'second!'], $second);
    }

    public function testIndependentlyOwnedSyntaxGeneratorsCanBeAdvancedAlternately(): void
    {
        $sources = ["---\nfirst: [one, two]\n---\nlast\n", "---\n- second\n---\n{third: value}\n"];
        $lexers = [Lexer::lex($sources[0]), Lexer::lex($sources[1])];
        $tokens = [[], []];
        $parsers = [(new Parser)->parse($sources[0]), (new Parser)->parse($sources[1])];
        $rebuilt = ['', ''];

        while ($lexers[0]->valid() || $lexers[1]->valid()) {
            foreach ($lexers as $index => $lexer) {
                if ($lexer->valid()) {
                    $tokens[$index][] = $lexer->current();
                    $lexer->next();
                }
            }
        }

        while ($parsers[0]->valid() || $parsers[1]->valid()) {
            foreach ($parsers as $index => $parser) {
                if ($parser->valid()) {
                    $rebuilt[$index] .= $parser->current()->toSource();
                    $parser->next();
                }
            }
        }

        $this->assertSame(iterator_to_array(Lexer::lex($sources[0])), $tokens[0]);
        $this->assertSame(iterator_to_array(Lexer::lex($sources[1])), $tokens[1]);
        $this->assertSame($sources, $rebuilt);
    }

    public function testLimitsRemainInvocationLocalWhenOptionsAreReusedAfterFailure(): void
    {
        $options = new ParseOptions(schema: Schema::core(), maxDepth: 2);

        try {
            Yaml::parse('[[too deep]]', $options);
            $this->fail('Expected a parse depth failure.');
        } catch (ParseException $exception) {
            $this->assertSame('DEPTH_LIMIT_EXCEEDED', $exception->diagnostic->code);
        }

        $this->assertSame(['valid'], Yaml::parse('[valid]', $options));
        $conversion = new ConversionOptions(maxAliasCount: 1);

        try {
            Yaml::parse('[&same value, *same]', conversion: $conversion);
            $this->fail('Expected an alias budget failure.');
        } catch (ConversionException $exception) {
            $this->assertStringContainsString('alias', $exception->getMessage());
        }

        $this->assertSame(['valid'], Yaml::parse('[valid]', conversion: $conversion));
    }

    public function testConcurrentFrontmatterOperationsKeepSharedOptionsDelimitersAndResultsIsolated(): void
    {
        $delimiters = new Delimiters('---');
        $schema = Schema::core()->withTags([new YieldingYamlStringTag]);
        $options = new ParseOptions(schema: $schema);
        $creation = new CreateOptions(schema: $schema);

        $exercise = static function (string $name, string $bodyLabel, string $dumpBody) use ($delimiters, $options, $creation): array {
            $parts = Frontmatter::split("---\ntitle: !pause {$name}\n---\n{$bodyLabel} body\n", $delimiters);
            $metadata = $parts->metadata($options);
            $document = $parts->parseDocument($options);
            $document?->set('title', "{$name}-updated");

            return [
                'metadata' => $metadata,
                'bodyReplaced' => $parts->replaceBody("{$bodyLabel} body 2\n"),
                'metadataReplaced' => $parts->replaceMetadata($document ?? [], creation: $creation),
                'dumped' => Frontmatter::dump(['title' => "{$name}-dumped"], $dumpBody, creation: $creation, delimiters: $delimiters),
            ];
        };

        [$first, $second, $invalid] = parallel([
            static fn (): array => $exercise('alpha', 'Alpha', "A\n"),
            static fn (): array => $exercise('beta', 'Beta', "B\n"),
            static function () use ($delimiters, $options): string {
                try {
                    Frontmatter::parse("---\ntitle: !pause invalid\n---\nBody\n", $options, delimiters: $delimiters);

                    return 'unexpected-success';
                } catch (ParseException $exception) {
                    return $exception->diagnostic->position?->line . ':' . $exception->diagnostic->message;
                }
            },
        ]);

        $this->assertSame(['title' => 'alpha'], $first['metadata']);
        $this->assertSame("---\ntitle: !pause alpha\n---\nAlpha body 2\n", $first['bodyReplaced']);
        $this->assertSame("---\ntitle: alpha-updated\n---\nAlpha body\n", $first['metadataReplaced']);
        $this->assertSame("---\ntitle: alpha-dumped\n---\nA\n", $first['dumped']);

        $this->assertSame(['title' => 'beta'], $second['metadata']);
        $this->assertSame("---\ntitle: !pause beta\n---\nBeta body 2\n", $second['bodyReplaced']);
        $this->assertSame("---\ntitle: beta-updated\n---\nBeta body\n", $second['metadataReplaced']);
        $this->assertSame("---\ntitle: beta-dumped\n---\nB\n", $second['dumped']);

        $this->assertSame('2:Rejected invalid value.', $invalid);
    }

    /**
     * Suspend native construction while its first object's identity is still live.
     */
    private function sharedValues(string $name): Generator
    {
        $shared = (object) ['name' => $name];
        yield $shared;
        usleep(1000);
        yield $shared;
    }
}

class YieldingYamlStringTag extends StringTag
{
    /**
     * Select the test tag explicitly without changing the core string definition.
     */
    public function name(): string
    {
        return '!pause';
    }

    /**
     * Suspend with a live parse context and optionally reenter the same schema.
     */
    public function resolve(string $value, ParseContext $context): string
    {
        usleep(1000);

        if ($value === 'invalid') {
            $context->error('Rejected invalid value.');
        } elseif ($value === 'warning') {
            $context->warning('Review warning value.');
        } elseif ($value === 'outer') {
            return $value . '(' . Yaml::parse('!pause inner', new ParseOptions(schema: $context->schema)) . ')';
        }

        return $value;
    }

    /**
     * Suspend while the writer owns the current document's anchors and formatting.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        usleep(1000);

        return parent::stringify($node, $context);
    }
}
