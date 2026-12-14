<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Tests\Yaml\Fixtures\ConformanceSuite;
use Hypervel\Tests\Yaml\Fixtures\Events;
use Hypervel\Tests\Yaml\Fixtures\Semantics;
use Hypervel\Yaml\Enums\CollectionStyle;
use Hypervel\Yaml\Nodes\Alias;
use Hypervel\Yaml\Nodes\Aliases;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use stdClass;

use function array_column;
use function array_is_list;
use function array_map;
use function array_push;
use function basename;
use function count;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_file;
use function is_float;
use function is_int;
use function json_decode;
use function property_exists;

class ConformanceTest extends TestCase
{
    #[DataProviderExternal(ConformanceSuite::class, 'cases')]
    public function testPublishedSyntaxAndDecodedScalarEvents(string $directory): void
    {
        $source = file_get_contents($directory . '/in.yaml');
        $stream = Yaml::parseDocuments($source);
        $errors = $stream->errors;

        foreach ($stream as $document) {
            array_push($errors, ...$document->errors);
        }

        if (is_file($directory . '/error')) {
            $this->assertNotEmpty($errors, 'Invalid input was accepted.');

            return;
        }

        $expectedCode = match (basename($directory)) {
            '2JQS', 'X38W' => 'DUPLICATE_KEY',
            '9MMA' => 'MISSING_CHAR',
            'SF5V' => 'BAD_DIRECTIVE',
            default => null,
        };

        if ($expectedCode !== null) {
            $this->assertSame([$expectedCode], array_column($errors, 'code'));

            if ($expectedCode !== 'DUPLICATE_KEY') {
                return;
            }
        } else {
            $this->assertSame([], array_map(fn ($error) => $error->describe(), $errors));
        }

        $this->assertSame(file_get_contents($directory . '/test.event'), Events::from($stream));

        if ($expectedCode !== null) {
            return;
        }

        $expected = is_file($directory . '/expected.json')
            ? json_decode(file_get_contents($directory . '/expected.json'), flags: JSON_THROW_ON_ERROR)
            : null;

        if ($expected !== null) {
            $this->assertCount(count($expected), $stream);
        }

        foreach ($stream as $index => $document) {
            if ($expected !== null) {
                $nativeCompatible = $this->assertJsonRepresentation($expected[$index], $document->value, new Aliases($document->value));

                // The suite's JSON describes tagged shapes, not binary/set/omap native projections.
                if ($nativeCompatible) {
                    $this->assertNativeJson($expected[$index], $document->toNative());
                }
            }

            foreach ([
                new DumpOptions,
                new DumpOptions(collectionStyle: CollectionStyle::Flow),
                new DumpOptions(collectionStyle: CollectionStyle::Block, indent: 4),
            ] as $options) {
                $yaml = $document->toYaml($options);
                $reparsed = Yaml::parseDocument($yaml, new ParseOptions(schema: $document->schema))->throwIfInvalid();
                $this->assertSame(Semantics::from($document->value), Semantics::from($reparsed->value), $yaml);
            }
        }
    }

    /**
     * Check independent JSON shapes and values without using native conversion as an oracle.
     */
    private function assertJsonRepresentation(mixed $expected, Node $node, Aliases $aliases): bool
    {
        if ($node instanceof Alias) {
            $node = $aliases->targets[$node];
        }

        $compatible = in_array($node->definition->name(), [
            'tag:yaml.org,2002:map', 'tag:yaml.org,2002:seq', 'tag:yaml.org,2002:str',
            'tag:yaml.org,2002:null', 'tag:yaml.org,2002:bool', 'tag:yaml.org,2002:int', 'tag:yaml.org,2002:float',
        ], true);

        if ($expected instanceof stdClass) {
            $this->assertInstanceOf(Mapping::class, $node);
            $this->assertCount(count(get_object_vars($expected)), $node);

            foreach ($node->pairs() as $pair) {
                $key = $pair->key instanceof Alias ? $aliases->targets[$pair->key] : $pair->key;
                $this->assertInstanceOf(Scalar::class, $key);
                $this->assertTrue(property_exists($expected, $key->source));
                $childCompatible = $this->assertJsonRepresentation($expected->{$key->source}, $pair->value, $aliases);
                $compatible = $compatible && $childCompatible;
            }
        } elseif (is_array($expected)) {
            $this->assertInstanceOf(Sequence::class, $node);
            $this->assertCount(count($expected), $node);

            foreach ($node as $index => $child) {
                $childCompatible = $this->assertJsonRepresentation($expected[$index], $child, $aliases);
                $compatible = $compatible && $childCompatible;
            }
        } else {
            $this->assertInstanceOf(Scalar::class, $node);
            $value = $compatible ? $node->value : $node->source;
            $this->assertSame(is_int($expected) && is_float($value) ? (float) $expected : $expected, $value);
        }

        return $compatible;
    }

    /**
     * Compare PHP values strictly without imposing an order on JSON object members.
     */
    private function assertNativeJson(mixed $expected, mixed $actual): void
    {
        if ($expected instanceof stdClass || is_array($expected)) {
            $this->assertIsArray($actual);
            $this->assertCount(count((array) $expected), $actual);

            if (is_array($expected)) {
                $this->assertTrue(array_is_list($actual));
            }

            foreach ($expected as $key => $value) {
                $this->assertArrayHasKey($key, $actual);
                $this->assertNativeJson($value, $actual[$key]);
            }
        } else {
            $this->assertSame(is_int($expected) && is_float($actual) ? (float) $expected : $expected, $actual);
        }
    }
}
