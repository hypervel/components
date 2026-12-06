<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function usort;

class MediaTypeTest extends TestCase
{
    public function testQuotedParametersRetainSeparatorsAndDecodeQuotedPairs(): void
    {
        $wire = ' Multipart/Form-Data; boundary="abc=def;ghi"; profile="a\"b"; charset="UTF-8"; empty="" ';
        $type = MediaType::parse($wire);

        $this->assertSame($wire, $type->value);
        $this->assertSame('multipart', $type->type);
        $this->assertSame('form-data', $type->subtype);
        $this->assertSame(['boundary' => 'abc=def;ghi', 'charset' => 'utf-8', 'empty' => '', 'profile' => 'a"b'], $type->parameters);
        $this->assertFalse($type->isRange());
        $this->assertSame($type->key(), MediaType::parse('multipart/form-data;empty="";CHARSET=utf-8;profile="a\"b";boundary="abc=def;ghi"')->key());
        $this->assertSame('application/json', MediaType::parse("\tapplication/json ; ;\t")->key());
    }

    #[DataProvider('matchingTypes')]
    public function testMatchingPreservesParameterMeaningAndRangeBoundaries(string $declared, string $actual, bool $expected): void
    {
        $this->assertSame($expected, MediaType::parse($declared)->matches(MediaType::parse($actual)));
    }

    /**
     * Supply concrete types and permitted media ranges.
     */
    public static function matchingTypes(): iterable
    {
        yield 'unrelated parameter' => ['application/json', 'APPLICATION/JSON;charset=utf-8', true];
        yield 'watch' => ['application/json;stream=watch', 'application/json;charset=utf-8;stream="watch"', true];
        yield 'missing watch' => ['application/json;stream=watch', 'application/json', false];
        yield 'case-sensitive watch' => ['application/json;stream=watch', 'application/json;stream=WATCH', false];
        yield 'case-insensitive charset' => ['text/plain;charset=UTF-8', 'TEXT/PLAIN;CHARSET="utf-8"', true];
        yield 'subtype wildcard' => ['application/*', 'application/problem+json', true];
        yield 'wildcard type mismatch' => ['application/*', 'text/plain', false];
        yield 'universal wildcard' => ['*/*', 'image/png', true];
        yield 'parameterized wildcard' => ['text/*;charset=utf-8', 'text/plain;charset=UTF-8', true];
        yield 'suffix is not compatibility' => ['application/json', 'application/problem+json', false];
        yield 'actual must be concrete' => ['*/*', 'application/*', false];
    }

    public function testSpecificityRanksConcreteTypesBeforeWildcardParameters(): void
    {
        $declarations = array_map(MediaType::parse(...), [
            '*/*;charset=utf-8',
            'text/*;charset=utf-8',
            'text/plain',
            'text/plain;charset=utf-8',
        ]);
        usort($declarations, static fn (MediaType $left, MediaType $right): int => $right->priority() <=> $left->priority());

        $this->assertSame([
            'text/plain;charset=utf-8',
            'text/plain',
            'text/*;charset=utf-8',
            '*/*;charset=utf-8',
        ], array_column($declarations, 'value'));
    }

    public function testOverlapRequiresCompatibleTypesAndSharedParameterValues(): void
    {
        $watch = MediaType::parse('application/json;stream=watch');
        $profile = MediaType::parse('application/json;profile=example');

        $this->assertSame($watch->priority(), $profile->priority());
        $this->assertTrue($watch->overlaps($profile));
        $this->assertTrue($profile->overlaps($watch));
        $this->assertFalse($watch->overlaps(MediaType::parse('application/json;stream=batch')));
        $this->assertFalse($watch->overlaps(MediaType::parse('text/*')));
        $this->assertTrue($watch->overlaps(MediaType::parse('application/*')));
        $this->assertTrue($watch->overlaps(MediaType::parse('*/*;charset=utf-8')));
    }

    public function testEncodingMediaListsPreserveQuotedCommasAndDeduplicateEquivalentTypes(): void
    {
        $types = MediaType::parseList(' application/json;profile="a,b;c\"d", image/*, APPLICATION/JSON;profile="a,b;c\"d" ');

        $this->assertCount(2, $types);
        $this->assertSame(['profile' => 'a,b;c"d'], $types[0]->parameters);
        $this->assertSame('application/json;profile="a,b;c\"d"', $types[0]->value);
        $this->assertSame('image/*', $types[1]->key());
    }

    #[DataProvider('invalidMediaLists')]
    public function testEncodingMediaListsRejectMalformedMembers(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        MediaType::parseList($value);
    }

    /**
     * Cover empty members and malformed quoted parameter boundaries.
     */
    public static function invalidMediaLists(): iterable
    {
        yield [''];
        yield ['application/json,'];
        yield ['application/json,,image/png'];
        yield ['application/json, image/png;profile="unterminated'];
        yield ['application/json garbage,image/png'];
        yield ['image/*+png'];
    }

    #[DataProvider('invalidDeclarations')]
    public function testInvalidSourceDeclarationsFailBeforeNormalization(string $declaration, string $reason): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        MediaType::parse($declaration);
    }

    /**
     * Supply malformed declarations and unsupported wildcard spellings.
     */
    public static function invalidDeclarations(): iterable
    {
        yield 'empty' => ['', 'Invalid media type'];
        yield 'missing subtype' => ['application', 'Invalid media type'];
        yield 'missing type' => ['/json', 'Invalid media type'];
        yield 'list' => ['application/json,application/xml', 'Invalid media type'];
        yield 'unterminated quote' => ['application/json;stream="watch', 'Invalid media type'];
        yield 'unescaped quote' => ['application/json;profile="a"b"', 'Invalid media type'];
        yield 'bare value' => ['application/json;charset', 'Invalid media type'];
        yield 'empty bare value' => ['application/json;charset=', 'Invalid media type'];
        yield 'unquoted separator' => ['multipart/form-data;boundary=abc=def', 'Invalid media type'];
        yield 'whitespace around equals' => ['text/plain;charset =utf-8', 'Invalid media type'];
        yield 'line break' => ["application/json\r\nX-Injected: yes", 'Invalid media type'];
        yield 'duplicate parameter' => ['text/plain;charset=utf-8;Charset=UTF-8', 'Duplicate parameter [charset]'];
        yield 'partial type wildcard' => ['app*/json', 'must use only'];
        yield 'suffix wildcard' => ['application/*+json', 'must use only'];
        yield 'wildcard type with subtype' => ['*/json', 'must use only'];
    }
}
