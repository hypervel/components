<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\Tests\SdkGenerator\TestCase;
use Hypervel\Yaml\BigInteger;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;

use function hash;
use function json_encode;
use function mb_convert_encoding;

class DocumentLoaderTest extends TestCase
{
    protected DocumentLoader $loader;

    /**
     * Create the loader for this test's source tree.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->loader = new DocumentLoader($this->files, new YamlLoader);
    }

    public function testLoadsEquivalentJsonAndYamlWithOriginalByteHashes(): void
    {
        $json = '{"objects":{"0":{},"1":{}},"list":[],"integer":42,"number":1.0,"nothing":null,"quoted":"9223372036854775808"}';
        $yaml = "objects: {0: {}, 1: {}}\nlist: []\ninteger: 42\nnumber: 1.0\nnothing: null\nquoted: '9223372036854775808'\n";

        foreach (['JSON' => $json, 'YAML' => $yaml, 'yMl' => $yaml] as $extension => $contents) {
            $file = "{$this->tempDir}/openapi.{$extension}";
            $this->files->put($file, $contents);
            $location = new SourcePointer('sdk.php', 'provider', $file);
            $document = $this->loader->load($location);

            $this->assertSame(hash('xxh128', $contents), $document->hash);
            $this->assertSame($location, $document->root->location);
            $this->assertSame($json, json_encode($document->root->toNative(), JSON_PRESERVE_ZERO_FRACTION));
            $this->assertSame(SourceKind::Object, $document->root->get('objects')->kind);
            $this->assertSame(SourceKind::Object, $document->root->get('objects')->get(0)->kind);
            $this->assertSame(SourceKind::Array, $document->root->get('list')->kind);
            $this->assertSame(42, $document->root->get('integer')->value);
            $this->assertSame(1.0, $document->root->get('number')->value);
            $this->assertSame('/objects/0', $document->root->get('objects')->get(0)->location->pointer);
        }
    }

    public function testHashesOriginalYamlEncodingBeforeParsing(): void
    {
        $contents = "\xFF\xFE" . mb_convert_encoding("name: caf\u{e9}\n", 'UTF-16LE', 'UTF-8');
        $file = "{$this->tempDir}/openapi.yaml";
        $this->files->put($file, $contents);
        $document = $this->loader->load(new SourcePointer('sdk.php', 'provider', $file));

        $this->assertSame("caf\u{e9}", $document->root->get('name')->value);
        $this->assertSame(hash('xxh128', $contents), $document->hash);
    }

    public function testPreservesOversizedIntegersInJsonAndYaml(): void
    {
        $json = '{"bounds":[18446744073709552000,-9223372036854775809],"quoted":"18446744073709552000"}';
        $yaml = "bounds: [18446744073709552000, -9223372036854775809]\nquoted: '18446744073709552000'\n";

        foreach (['json' => $json, 'yaml' => $yaml] as $extension => $contents) {
            $file = "{$this->tempDir}/openapi.{$extension}";
            $this->files->put($file, $contents);
            $root = $this->loader->load(new SourcePointer('sdk.php', 'provider', $file))->root;

            foreach (['18446744073709552000', '-9223372036854775809'] as $index => $digits) {
                $node = $root->get('bounds')->get($index);
                $this->assertSame(SourceKind::Integer, $node->kind);
                $this->assertInstanceOf(BigInteger::class, $node->value);
                $this->assertSame($digits, $node->value->toString());
                $this->assertSame('/bounds/' . $index, $node->location->pointer);
                $this->assertSame($node->value, $root->toNative()->bounds[$index]);
            }

            $this->assertSame(SourceKind::String, $root->get('quoted')->kind);
            $this->assertSame($json, $root->describe());
        }
    }

    #[DataProvider('invalidJson')]
    public function testRejectsInvalidJsonWithSourceContext(string $contents, string $pointer, string $message): void
    {
        $file = "{$this->tempDir}/openapi.json";
        $this->files->put($file, $contents);

        try {
            $this->loader->load(new SourcePointer('sdk.php', 'provider', $file));
            $this->fail('The source must be rejected.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame('sdk.php', $exception->location->definition);
            $this->assertSame('provider', $exception->location->source);
            $this->assertSame($file, $exception->location->file);
            $this->assertSame($pointer, $exception->location->pointer);
            $this->assertStringContainsString($message, $exception->getMessage());

            if ($contents === '{') {
                $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
            }
        }
    }

    /**
     * Supply syntax and numeric failures at different source depths.
     */
    public static function invalidJson(): array
    {
        return [
            'syntax' => ['{', '', 'Syntax error'],
            'nonfinite' => ['{"value":1e999}', '/value', 'Non-finite'],
        ];
    }

    public function testJsonRetainsLastDuplicateMemberAndQuotedLargeNumbers(): void
    {
        $file = "{$this->tempDir}/openapi.json";
        $this->files->put($file, '{"value":9223372036854775808,"value":"9223372036854775808","negativeZero":-0.0}');
        $document = $this->loader->load(new SourcePointer('sdk.php', 'provider', $file));

        $this->assertSame('9223372036854775808', $document->root->get('value')->value);
        $this->assertSame('-0.0', json_encode($document->root->get('negativeZero')->value, JSON_PRESERVE_ZERO_FRACTION));
    }

    public function testRejectsUnsupportedExtensionsBeforeOpeningTheFile(): void
    {
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Source files must use a .json, .yaml or .yml extension.');

        $this->loader->load(new SourcePointer('sdk.php', 'provider', "{$this->tempDir}/missing.txt"));
    }

    public function testMissingFileIncludesDefinitionAndSource(): void
    {
        $location = new SourcePointer('sdk.php', 'provider', "{$this->tempDir}/missing.json");

        try {
            $this->loader->load($location);
            $this->fail('A missing file must fail.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($location, $exception->location);
            $this->assertInstanceOf(FileNotFoundException::class, $exception->getPrevious());
        }
    }
}
