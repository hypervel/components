<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_slice;
use function implode;
use function json_encode;
use function str_repeat;

class YamlLoaderTest extends TestCase
{
    public function testPreservesJsonValuesAndNumericKinds(): void
    {
        $cases = [
            ['{}', '{}'],
            ['[]', '[]'],
            ['null', 'null'],
            ['true', 'true'],
            ['42', '42'],
            ['!!int 42', '42'],
            ['"9223372036854775808"', '"9223372036854775808"'],
            ['1.0', '1.0'],
            ['1e3', '1000.0'],
            ['-0.0', '-0.0'],
            ['!!float 1', '1.0'],
            ["text: first\n\n  second\n", '{"text":"first\nsecond"}'],
            ["text: >\n  first\n  second\n", '{"text":"first second\n"}'],
            ["text: |\n  first\n  second\n", '{"text":"first\nsecond\n"}'],
            ['text: "a\tb"', '{"text":"a\tb"}'],
            ['{object: {}, array: [], nothing: null}', '{"object":{},"array":[],"nothing":null}'],
            ['!!str true', '"true"'],
            ['!!bool false', 'false'],
            ['!!null null', 'null'],
            ['!!seq [!!map {key: value}]', '[{"key":"value"}]'],
            ['"<<": 5', '{"<<":5}'],
            ['__proto__: {safe: true}', '{"__proto__":{"safe":true}}'],
        ];

        $results = $this->convert(array_column($cases, 0));

        foreach ($cases as $index => [$yaml, $expected]) {
            $this->assertInstanceOf(SourceNode::class, $results[$index], $yaml);
            $this->assertSame($expected, json_encode($results[$index]->toNative(), JSON_PRESERVE_ZERO_FRACTION), $yaml);
        }
    }

    public function testPreservesCanonicalKeysAndAliasValuesWithoutMutation(): void
    {
        $cases = [
            ['200: {description: OK}', '{"200":{"description":"OK"}}'],
            ['true: yes', '{"true":"yes"}'],
            ['1.5: value', '{"1.5":"value"}'],
            ['1.0: value', '{"1.0":"value"}'],
            ['9223372036854775808: value', '{"9223372036854775808":"value"}'],
            ["&status 200: OK\nvalue: *status", '{"200":"OK","value":200}'],
            ["anchor: &key 200\n*key : value", '{"anchor":200,"200":"value"}'],
            ["- &value 1\n- *value\n- &value 2\n- *value", '[1,1,2,2]'],
            ["anchor: &key '<<'\n*key : 5", '{"anchor":"<<","<<":5}'],
        ];

        $results = $this->convert(array_column($cases, 0));

        foreach ($cases as $index => [$yaml, $expected]) {
            $this->assertInstanceOf(SourceNode::class, $results[$index], $yaml);
            $this->assertSame($expected, json_encode($results[$index]->toNative(), JSON_PRESERVE_ZERO_FRACTION), $yaml);
        }
    }

    public function testUsesLibraryMergePrecedence(): void
    {
        $cases = [
            ['{<<: [{a: 1}, {a: 2, b: 3}]}', '{"a":1,"b":3}'],
            ['{a: 4, <<: {a: 1, b: 2}}', '{"a":4,"b":2}'],
            ['{<<: {a: 1, b: 2}, a: 4}', '{"b":2,"a":4}'],
            ['{!!merge other: {a: 1}}', '{"a":1}'],
            ["base: &base {a: 1}\ncopy: {<<: *base, b: 2}", '{"base":{"a":1},"copy":{"a":1,"b":2}}'],
            ["&key <<: {a: 1}\nnested: { *key : {b: 2} }", '{"a":1,"nested":{"b":2}}'],
        ];

        $results = $this->convert(array_column($cases, 0));

        foreach ($cases as $index => [$yaml, $expected]) {
            $this->assertInstanceOf(SourceNode::class, $results[$index], $yaml);
            $this->assertSame($expected, json_encode($results[$index]->toNative(), JSON_PRESERVE_ZERO_FRACTION), $yaml);
        }
    }

    public function testPreservesLargeIntegerSpellingsAndAliasesAsExactValues(): void
    {
        $cases = [
            ['9223372036854775808', '9223372036854775808'],
            ['!!int -9223372036854775809', '-9223372036854775809'],
            ['0x8000000000000000', '9223372036854775808'],
            ['0o1000000000000000000000', '9223372036854775808'],
            ["&key 9223372036854775808: valid\nvalue: *key\n", '{"9223372036854775808":"valid","value":9223372036854775808}'],
        ];

        foreach ($this->convert(array_column($cases, 0)) as $index => $result) {
            $this->assertInstanceOf(SourceNode::class, $result);
            $this->assertSame($cases[$index][1], $result->describe());
        }
    }

    public function testRejectsValuesThatCannotBePreservedAsJson(): void
    {
        $cases = [
            ['.nan', 'Non-finite'],
            ['.inf', 'Non-finite'],
            ['-.inf', 'Non-finite'],
            ['!!float 1e999', 'finite PHP float range'],
            ['+200: value', 'Quote the YAML key'],
            ['0xC8: value', 'Quote the YAML key'],
            ['1e3: value', 'Quote the YAML key'],
            ['TRUE: value', 'Quote the YAML key'],
            ['null: value', 'Quote the intended key'],
            ["? [a, b]\n: value", 'Quote the intended key'],
            ["200: first\n'200': second", 'Distinct YAML keys'],
            ['{ <<: { 200: first }, "200": second }', 'Distinct YAML keys'],
            ["value: &key 0xC8\n*key : value", 'Quote the YAML key'],
            ['&cycle [*cycle]', 'cyclic YAML graph'],
            ['*missing', 'no preceding anchor'],
            ['!!timestamp 2026-01-01', 'Unresolved YAML tag'],
            ['!!binary aGVsbG8=', 'Unresolved YAML tag'],
            ['!!set {a, b}', 'Unresolved YAML tag'],
            ['!!merge <<', 'A merge key cannot be used'],
            ["&key <<: {a: 1}\nvalue: *key", 'A merge key cannot be used'],
            ["&key <<: {a: 1}\n*key : 5", 'Mapping keys must be unique'],
        ];

        $results = $this->convert(array_column($cases, 0));

        foreach ($cases as $index => [$yaml, $expected]) {
            $this->assertInstanceOf(InvalidOpenApiException::class, $results[$index], $yaml);
            $this->assertSame("{$index}.yaml", $results[$index]->location->file);
            $this->assertStringContainsString($expected, $results[$index]->getMessage(), $yaml);
            $this->assertGreaterThanOrEqual(1, $results[$index]->sourceLine, $yaml);
            $this->assertGreaterThanOrEqual(1, $results[$index]->sourceColumn, $yaml);
        }
    }

    public function testLoaderCanBeReusedAfterFailuresWithoutKeepingSourceState(): void
    {
        $results = $this->convert([
            "---\na: 1\n---\nb: 2",
            'a: [',
            'a: !custom value',
            "a: 1\na: 2",
            '<<: 5',
            'valid: true',
        ]);

        foreach (array_slice($results, 0, 5) as $index => $result) {
            $this->assertInstanceOf(InvalidOpenApiException::class, $result);
            $this->assertSame("{$index}.yaml", $result->location->file);
        }

        $this->assertInstanceOf(SourceNode::class, $results[5]);
        $this->assertSame('5.yaml', $results[5]->location->file);
        $this->assertTrue($results[5]->get('valid')->value);
    }

    public function testHonorsExplicitStringTagsOnMergeLikeKeys(): void
    {
        $results = $this->convert(['!!str <<: {x: 1}', '! <<: {x: 1}', '!!str <<: 5', '! <<: 5']);

        foreach ($results as $index => $result) {
            $this->assertInstanceOf(SourceNode::class, $result);
            $this->assertSame($index < 2 ? '{"<<":{"x":1}}' : '{"<<":5}', json_encode($result->toNative()));
        }
    }

    #[DataProvider('locatedFailures')]
    public function testReportsPolicyAndConversionFailuresAtOriginalOccurrences(string $yaml, string $pointer, int $line, int $column): void
    {
        try {
            (new YamlLoader)->load($yaml, new SourcePointer('sdk.php', 'provider', 'openapi.yaml'));
            $this->fail('The source must fail its OpenAPI policy.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);
            $this->assertSame($line, $exception->sourceLine);
            $this->assertSame($column, $exception->sourceColumn);
        }
    }

    /**
     * Locate alias failures at their use and conversion errors at their source range.
     */
    public static function locatedFailures(): array
    {
        return [
            'noncanonical alias key' => ["number: &key 0xC8\n*key : value\n", '', 2, 1],
            'conversion collision' => ["200: first\n'200': second\n", '', 1, 1],
            'sequence item' => ["items:\n  - 1\n  - .nan\n", '/items/1', 3, 5],
        ];
    }

    public function testParserExceptionReportsItsPositionOnceWithoutAnEmbeddedExcerpt(): void
    {
        $entries = ['&left0 [value]', '&right0 [value]'];

        for ($index = 1; $index <= Yaml::DEFAULT_MAX_DEPTH; ++$index) {
            $previous = $index - 1;
            $entries[] = "&left{$index} [*left{$previous}]";
            $entries[] = "&right{$index} [*right{$previous}]";
        }

        $last = Yaml::DEFAULT_MAX_DEPTH;
        $entries[] = "{? *left{$last} : one, ? *right{$last} : two}";
        $source = '[' . implode(', ', $entries) . ']';

        try {
            (new YamlLoader)->load($source, new SourcePointer('sdk.php', 'provider', 'openapi.yaml'));
            $this->fail('The alias-expanded key comparison must exceed the parser depth limit.');
        } catch (InvalidOpenApiException $exception) {
            $this->assertInstanceOf(ParseException::class, $exception->getPrevious());
            $this->assertSame(1, $exception->sourceLine);
            $this->assertSame(1, $exception->sourceColumn);
            $this->assertSame(
                'openapi.yaml# (source: provider, definition: sdk.php) at line 1, column 1: The maximum YAML comparison depth was exceeded.',
                $exception->getMessage(),
            );
        }
    }

    public function testRejectsYaml11AndInvalidEncoding(): void
    {
        $results = $this->convert(["%YAML 1.1\n---\non: true\n", "invalid: \xff", 'value: true']);

        $this->assertInstanceOf(InvalidOpenApiException::class, $results[0]);
        $this->assertStringContainsString('must use YAML 1.2', $results[0]->getMessage());
        $this->assertInstanceOf(InvalidOpenApiException::class, $results[1]);
        $this->assertNotNull($results[1]->getPrevious());
        $this->assertSame('1.yaml', $results[1]->location->file);
        $this->assertTrue($results[2]->get('value')->value);
    }

    public function testRetainsParserAndConversionLimits(): void
    {
        $results = $this->convert([
            str_repeat('[', 513) . '0' . str_repeat(']', 513),
            "first: &first [1, 2, 3, 4, 5]\nsecond: &second [*first, *first, *first, *first, *first]\nthird: &third [*second, *second, *second, *second, *second]\nfourth: [*third, *third, *third, *third, *third]\n",
        ]);

        foreach ($results as $index => $result) {
            $this->assertInstanceOf(InvalidOpenApiException::class, $result);
            $this->assertSame("{$index}.yaml", $result->location->file);
            $this->assertNotNull($result->getPrevious());
        }
    }

    /**
     * Exercise repeated independent loads through one native loader.
     *
     * @param list<string> $documents
     * @return list<InvalidOpenApiException|SourceNode>
     */
    protected function convert(array $documents): array
    {
        $loader = new YamlLoader;
        $results = [];

        foreach ($documents as $index => $contents) {
            try {
                $results[] = $loader->load($contents, new SourcePointer('sdk.php', 'provider', "{$index}.yaml"));
            } catch (InvalidOpenApiException $exception) {
                $results[] = $exception;
            }
        }

        return $results;
    }
}
