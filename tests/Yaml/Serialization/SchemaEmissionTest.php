<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Serialization;

use DateTimeImmutable;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use Hypervel\Yaml\Serialization\Stringifier;
use Hypervel\Yaml\Serialization\StringifyContext;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function iterator_to_array;
use function strlen;
use function substr;

class SchemaEmissionTest extends TestCase
{
    #[DataProvider('schemaChanges')]
    public function testDestinationSchemaControlsPresentationWithoutChangingTheNode(string $source, string $from, string $to, string $expected): void
    {
        $document = Yaml::parseDocument($source, new ParseOptions(schema: Schema::$from()))->throwIfInvalid();
        $original = $document->value;
        $definition = $original->definition;
        $schema = $original->schema;
        $document->schema = Schema::$to();
        $output = (new Stringifier($document))->stringify();
        $this->assertSame($expected . "\n", $output);
        $parsed = Yaml::parseDocument($output, new ParseOptions(schema: $document->schema))->throwIfInvalid();
        $this->assertSame($original->value, $parsed->value->value);
        $this->assertSame($definition, $original->definition);
        $this->assertSame($schema, $original->schema);
        $this->assertSame($original, $document->value);
    }

    /**
     * Cover imported definitions, changed numeric grammars and explicit tags.
     */
    public static function schemaChanges(): iterable
    {
        yield ['42', 'core', 'core', '42'];
        yield ['052', 'yaml11', 'core', '0o52'];
        yield ['-052', 'yaml11', 'core', '-42'];
        yield ['0o52', 'core', 'yaml11', '052'];
        yield ['1:00', 'yaml11', 'core', '60'];
        yield ['1:00.0', 'yaml11', 'core', '60.0'];
        yield ['1.0e+3', 'yaml11', 'core', '1.0e+3'];
        yield ['!!int 052', 'yaml11', 'core', '!!int 0o52'];
        yield ['!!float 1', 'core', 'json', '!!float 1.0'];
    }

    public function testImportedDefaultNodesDoNotAcquireRedundantTags(): void
    {
        $source = Yaml::parseDocument('42')->throwIfInvalid();
        $target = Yaml::parseDocument('count: 0')->throwIfInvalid();
        $target->value->set('count', $source->value);
        $this->assertSame("count: 42\n", (new Stringifier($target))->stringify());
    }

    public function testKnownTimestampsRemainExplicitUnlessEnabledInTheActiveSchema(): void
    {
        $date = new DateTimeImmutable('2020-01-02T03:04:05Z');
        $document = Document::from($date);
        $this->assertSame("!!timestamp 2020-01-02T03:04:05Z\n", (new Stringifier($document))->stringify());
        $document->schema = Schema::yaml11();
        $this->assertSame("2020-01-02T03:04:05Z\n", (new Stringifier($document))->stringify());
    }

    public function testDisabledImplicitMergesKeepTheirExplicitMeaning(): void
    {
        $schema = Schema::core()->withMergeKeys();
        $document = Yaml::parseDocument('<<: {a: one}', new ParseOptions(schema: $schema))->throwIfInvalid();
        $document->schema = $schema->withMergeKeys(false);
        $output = (new Stringifier($document))->stringify();
        $this->assertStringContainsString('!!merge <<:', $output);
        $parsed = Yaml::parseDocument($output, new ParseOptions(schema: $document->schema))->throwIfInvalid();
        $this->assertSame('tag:yaml.org,2002:merge', iterator_to_array($parsed->value->pairs())[0]->key->definition->name());
    }

    public function testCustomSerializerReplacementUsesTheSameSemanticTag(): void
    {
        $source = Schema::core()->withTags([new EmissionCountTag('old')]);
        $target = Schema::core()->withTags([new EmissionCountTag('new')]);
        $document = Document::from(42, new CreateOptions(schema: $source, tag: '!count'));
        $document->schema = $target;
        $output = (new Stringifier($document))->stringify();
        $this->assertSame("!count new42\n", $output);
        $this->assertSame(42, Yaml::parseDocument($output, new ParseOptions(schema: $target))->throwIfInvalid()->value->value);
    }

    public function testUnavailableTypesRetainTheirExplicitTag(): void
    {
        $document = Document::from(true);
        $document->schema = Schema::failsafe();
        $this->assertSame("!!bool true\n", (new Stringifier($document))->stringify());
    }

    public function testReplacementDefinitionRejectsUnsupportedNativeValues(): void
    {
        $document = Document::from(INF);
        $document->schema = Schema::json();
        $this->expectException(InvalidArgumentException::class);
        (new Stringifier($document))->stringify();
    }
}

class EmissionCountTag extends ScalarTag
{
    /**
     * Select a test presentation for the same semantic count tag.
     */
    public function __construct(private readonly string $prefix)
    {
    }

    /**
     * Return the shared tag name.
     */
    public function name(): string
    {
        return '!count';
    }

    /**
     * Resolve the test's prefixed integer spelling.
     */
    public function resolve(string $value, ParseContext $context): int
    {
        return (int) substr($value, strlen($this->prefix));
    }

    /**
     * Emit a count using the selected test presentation.
     */
    public function stringify(Scalar $node, StringifyContext $context): string
    {
        return $this->prefix . $node->value;
    }
}
