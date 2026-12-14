<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Generator;
use Hypervel\Tests\TestCase;
use Hypervel\Tests\Yaml\Fixtures\Semantics;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_unique;
use function array_values;
use function basename;
use function dirname;
use function glob;
use function implode;
use function json_decode;
use function str_starts_with;

class JsonCorpusTest extends TestCase
{
    #[DataProvider('cases')]
    public function testJsonEdgeCasesFollowYamlRulesAndRetainTheirValues(string $file): void
    {
        $name = basename($file, '.json');
        $expectedError = match ($name) {
            'y_object_duplicated_key', 'y_object_duplicated_key_and_value',
            'object_same_key_different_values', 'object_same_key_same_value',
            'object_same_key_unclear_values' => 'DUPLICATE_KEY',
            'n_structure_100000_opening_arrays', 'n_structure_open_array_object' => 'DEPTH_LIMIT_EXCEEDED',
            'string_1_escaped_invalid_codepoint', 'string_2_escaped_invalid_codepoints',
            'string_3_escaped_invalid_codepoints' => 'BAD_DQ_ESCAPE',
            'string_1_invalid_codepoint', 'string_2_invalid_codepoints',
            'string_3_invalid_codepoints' => 'INVALID_ENCODING',
            default => null,
        };
        $mustSucceed = $expectedError === null
            && (str_starts_with($name, 'y_') || basename(dirname($file)) === 'test_transform');
        $source = file_get_contents($file);

        try {
            $document = Yaml::parseDocument($source);
        } catch (ParseException $exception) {
            $this->assertFalse($mustSucceed, $exception->getMessage());

            if ($expectedError !== null) {
                $this->assertSame($expectedError, $exception->diagnostic->code);
            } else {
                $this->assertContains($exception->diagnostic->code, ['INVALID_ENCODING', 'DEPTH_LIMIT_EXCEEDED']);
            }

            return;
        }

        if ($expectedError === 'DEPTH_LIMIT_EXCEEDED' || $expectedError === 'INVALID_ENCODING') {
            $this->fail('Expected parsing to stop with a ParseException.');
        }

        if ($expectedError !== null) {
            $this->assertSame([$expectedError], array_values(array_unique(array_column($document->errors, 'code'))));

            return;
        }

        if ($document->errors !== []) {
            $this->assertFalse($mustSucceed, implode("\n", array_column($document->errors, 'message')));

            return;
        }

        if (str_starts_with($name, 'y_')) {
            $this->assertSame(json_decode($source, true, flags: JSON_THROW_ON_ERROR), $document->toNative());
        }

        $yaml = $document->toYaml();
        $reparsed = Yaml::parseDocument($yaml)->throwIfInvalid();
        $this->assertSame(Semantics::from($document->value), Semantics::from($reparsed->value), $yaml);
    }

    /**
     * Read every upstream parsing and transformation case without network access.
     */
    public static function cases(): Generator
    {
        foreach (['test_parsing', 'test_transform'] as $directory) {
            foreach (glob(__DIR__ . '/Fixtures/Json/' . $directory . '/*.json') as $file) {
                yield $directory . '/' . basename($file) => [$file];
            }
        }
    }
}
