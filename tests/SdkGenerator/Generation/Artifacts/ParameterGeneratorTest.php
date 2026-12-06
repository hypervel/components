<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Saloon\Data\MultipartValue;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\SdkGenerator\Generation\Artifacts\ParameterGenerator;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\Tests\SdkGenerator\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;

use function hash;
use function iterator_to_array;
use function method_exists;

class ParameterGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('pathStyles')]
    public function testPathStylesRetainStructuralDelimiters(string $style, bool $explode, mixed $value, string $expected): void
    {
        $class = $this->generate(['path']);

        $this->assertSame($expected, $class::path('color', $value, $style, $explode, '/color'));
    }

    /**
     * Cover the OpenAPI path style matrix and escaped member data.
     */
    public static function pathStyles(): iterable
    {
        foreach ([false, true] as $explode) {
            yield ['simple', $explode, 'blue', 'blue'];
            yield ['simple', $explode, ['blue', 'black'], 'blue,black'];
            yield ['label', $explode, 'blue', '.blue'];
            yield ['matrix', $explode, 'blue', ';color=blue'];
        }

        yield ['simple', false, (object) ['R' => 100, 'G' => 200], 'R,100,G,200'];
        yield ['simple', true, (object) ['R' => 100, 'G' => 200], 'R=100,G=200'];
        yield ['label', false, ['blue', 'black'], '.blue,black'];
        yield ['label', true, ['blue', 'black'], '.blue.black'];
        yield ['label', false, (object) ['R' => 100, 'G' => 200], '.R,100,G,200'];
        yield ['label', true, (object) ['R' => 100, 'G' => 200], '.R=100.G=200'];
        yield ['matrix', false, ['blue', 'black'], ';color=blue,black'];
        yield ['matrix', true, ['blue', 'black'], ';color=blue;color=black'];
        yield ['matrix', false, (object) ['R' => 100, 'G' => 200], ';color=R,100,G,200'];
        yield ['matrix', true, (object) ['R' => 100, 'G' => 200], ';R=100;G=200'];
        yield ['simple', false, 'a/b?c#d', 'a%2Fb%3Fc%23d'];
        yield ['simple', true, ['a,b', '%2F'], 'a%2Cb,%252F'];
        yield ['simple', false, null, ''];
        yield ['label', false, null, '.'];
        yield ['matrix', false, null, ';color'];
        yield ['matrix', true, ['', false, 0], ';color;color=false;color=0'];
    }

    #[DataProvider('queryStyles')]
    public function testQueryExpansionKeepsPairsAndEncodesOnlyTheirData(mixed $value, bool $explode, string $separator, bool $deep, string $expected): void
    {
        $class = $this->generate(['query']);

        $this->assertSame($expected, $class::query('color', $value, $explode, '/color', $separator, $deep));
    }

    /**
     * Cover form, deepObject and both delimited styles, including Swagger separators.
     */
    public static function queryStyles(): iterable
    {
        yield ['blue', false, ',', false, 'color=blue'];
        yield [['blue', 'black'], false, ',', false, 'color=blue,black'];
        yield [['blue', 'black'], true, ',', false, 'color=blue&color=black'];
        yield [(object) ['R' => 100, 'G' => 200], false, ',', false, 'color=R,100,G,200'];
        yield [(object) ['R' => 100, 'G' => 200], true, ',', false, 'R=100&G=200'];
        yield [(object) ['R' => 100, 'G' => 200], true, ',', true, 'color%5BR%5D=100&color%5BG%5D=200'];
        yield [['a b', 'c'], false, ' ', false, 'color=a%20b%20c'];
        yield [['a|b', 'c'], false, '|', false, 'color=a%7Cb%7Cc'];
        yield [['a', 'b'], false, "\t", false, 'color=a%09b'];
        yield [(object) ['R' => 100, 'G' => 200], false, ' ', false, 'color=R%20100%20G%20200'];
        yield [null, true, ',', false, 'color='];
        yield [false, true, ',', false, 'color=false'];
        yield [0, true, ',', false, 'color=0'];
        yield ['', true, ',', false, 'color='];
        yield [[], true, ',', false, ''];
        yield [(object) [], true, ',', true, ''];
        yield [(object) ['R' => null, 'G' => ''], true, ',', false, 'R=&G='];
    }

    public function testReservedExpansionPreservesTriplesButNotBarePercentCharacters(): void
    {
        $class = $this->generate(['query']);
        $value = '/path?value=%2f%20%zz&plus=+[]';

        $this->assertSame('name=/path?value=%2f%20%25zz&plus=+[]', $class::query('name', $value, true, '/name', allowReserved: true));
        $this->assertSame('name=%2Fpath%3Fvalue%3D%252f%2520%25zz%26plus%3D%2B%5B%5D', $class::query('name', $value, true, '/name'));
        $this->assertSame('display%20name=a%20b', $class::query('display name', 'a b', true, '/name'));
        $this->assertSame('display+name=a+b', $class::query('display name', 'a b', true, '/name', encoding: 'form'));
    }

    public function testMultipartPairsRemainUnescapedAndDoNotSplitDataOnDelimiters(): void
    {
        $class = $this->generate(['pairs']);

        $this->assertSame([['color', 'a&b'], ['color', 'c=d']], $class::pairs('color', ['a&b', 'c=d'], true, '/color', encoding: 'none'));
        $this->assertSame([['color', 'a b|c']], $class::pairs('color', ['a b', 'c'], false, '/color', separator: '|', encoding: 'none'));
        $this->assertSame([['color[R]', '# &']], $class::pairs('color', (object) ['R' => '# &'], true, '/color', deep: true, encoding: 'none', allowReserved: true));
    }

    #[DataProvider('bracketedPairs')]
    public function testBracketedArraysOnlyChangeRepeatedArrayNames(mixed $value, bool $explode, bool $deep, string $encoding, array $expected): void
    {
        $class = $this->generate(['pairs'], bracketedArrays: true);

        $this->assertSame($expected, $class::pairs('filter', $value, $explode, '/filter', deep: $deep, encoding: $encoding));
    }

    /**
     * Cover bracketed repetition without altering scalars, objects or joined arrays.
     */
    public static function bracketedPairs(): iterable
    {
        yield 'query array' => [['a b', 'c'], true, false, 'uri', [['filter%5B%5D', 'a%20b'], ['filter%5B%5D', 'c']]];
        yield 'form array' => [['a b', 'c'], true, false, 'form', [['filter%5B%5D', 'a+b'], ['filter%5B%5D', 'c']]];
        yield 'multipart array' => [['a&b', 'c=d'], true, false, 'none', [['filter[]', 'a&b'], ['filter[]', 'c=d']]];
        yield 'scalar filter' => ['Any', true, false, 'uri', [['filter', 'Any']]];
        yield 'null' => [null, true, false, 'uri', [['filter', '']]];
        yield 'empty array' => [[], true, false, 'uri', []];
        yield 'joined array' => [[0, false], false, false, 'uri', [['filter', '0,false']]];
        yield 'object' => [(object) ['id' => 1], true, false, 'uri', [['id', '1']]];
        yield 'deep object' => [(object) ['id' => 1], true, true, 'uri', [['filter%5Bid%5D', '1']]];
    }

    public function testHeadersAndCookiesDistinguishAnEmptyValueFromAnEmptyCollection(): void
    {
        $class = $this->generate(['header', 'cookie']);

        $this->assertSame('a b,c/d', $class::header(['a b', 'c/d'], false, '/header'));
        $this->assertSame('R=100,G=200', $class::header((object) ['R' => 100, 'G' => 200], true, '/header'));
        $this->assertSame('', $class::header(null, false, '/header'));
        $this->assertNull($class::header([], false, '/header'));
        $this->assertSame('a%20b,c%2Fd', $class::cookie(['a b', 'c/d'], false, '/cookie'));
        $this->assertSame('', $class::cookie(null, true, '/cookie'));
        $this->assertNull($class::cookie([], false, '/cookie'));
    }

    public function testRackFieldsKeepNestedNamesAndEmptyListClearing(): void
    {
        $class = $this->generate(['rackPairs']);
        $value = (object) [
            'settings' => (object) ['enabled' => false, 'name' => 'a&b', 'unset' => null, 'nested' => ['a' => 1]],
            'topics' => [],
            'roles' => [0, 30],
        ];

        $this->assertSame([
            ['input[settings][enabled]', 'false'],
            ['input[settings][name]', 'a&b'],
            ['input[settings][unset]', ''],
            ['input[settings][nested][a]', '1'],
            ['input[topics]', ''],
            ['input[roles][]', '0'],
            ['input[roles][]', '30'],
        ], iterator_to_array($class::rackPairs('input', $value, '/input'), false));
        $this->assertSame([['topics', '']], iterator_to_array($class::rackPairs('topics', [], '/topics'), false));
    }

    #[DataProvider('unsupportedRackValues')]
    public function testDynamicRackFieldsRejectAmbiguousRowsAndFiles(mixed $value): void
    {
        $class = $this->generate(['rackPairs']);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[/input/value/0]');

        iterator_to_array($class::rackPairs('input', (object) ['value' => [$value]], '/input'), false);
    }

    /**
     * Cover dynamic values without a schema-proven row boundary.
     */
    public static function unsupportedRackValues(): iterable
    {
        yield 'object row' => [(object) ['name' => 'row']];
        yield 'nested list' => [[1, 2]];
        yield 'file' => [Utils::streamFor('file')];
    }

    public function testMultipartPartsPreserveStreamsAndMergeHeadersWithoutChangingTheCallerValue(): void
    {
        $class = $this->generate(['part']);
        $stream = Utils::streamFor('encoded bytes');
        $original = new MultipartValue('upload', $stream, 'image.png', [
            'CONTENT-TYPE' => 'image/png',
            'Content-Transfer-Encoding' => 'base64',
            'X-Checksum' => ['first', 'second'],
        ]);
        $part = $class::part(
            'upload',
            $original,
            '/upload',
            ['Content-Type' => 'application/octet-stream', 'X-Version' => 'default'],
            ['content-type' => 'image/jpeg', 'x-version' => 'custom'],
            ['x-CHECKSUM'],
        );

        $this->assertNotSame($original, $part);
        $this->assertSame($stream, $part->value);
        $this->assertSame(0, $stream->tell());
        $this->assertSame('image.png', $part->filename);
        $this->assertSame([
            'content-type' => 'image/png', 'x-version' => 'custom',
            'content-transfer-encoding' => 'base64', 'x-checksum' => ['first', 'second'],
        ], $part->headers);
        $this->assertArrayNotHasKey('x-version', $original->headers);
        $this->assertSame('plain', $class::part('value', 'plain', '/value')->value);
        $this->assertFalse(method_exists($class, 'scalar'));
    }

    public function testParameterCookiesUseThePendingHostAndTransport(): void
    {
        $class = $this->generate(['applyCookie']);

        foreach (['https', 'http'] as $scheme) {
            $request = Double::for(PendingRequest::class)->strict();
            $request->expects('uri')->returns(new Uri($scheme . '://tenant.test/value'));
            $request->expects('withCookie')->with(Argument::capture($cookie));

            $class::applyCookie($request, 'preference', '');

            $this->assertInstanceOf(SetCookie::class, $cookie);
            $data = $cookie->toArray();
            $this->assertSame('preference', $data['Name']);
            $this->assertSame('', $data['Value']);
            $this->assertSame('tenant.test', $data['Domain']);
            $this->assertTrue($data['HostOnly']);
            $this->assertSame($scheme === 'https', $data['Secure']);
            $this->assertTrue($data['Discard']);
        }

        $this->assertFalse(method_exists($class, 'scalar'));
    }

    #[DataProvider('invalidValues')]
    public function testUnrepresentableValuesFailAtTheirInputPointer(string $method, array $arguments, string $pointer): void
    {
        $class = $this->generate([$method]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[' . $pointer . ']');

        $class::{$method}(...$arguments);
    }

    /**
     * Cover unsupported nested expansion, absent paths and unsafe reserved fragments.
     */
    public static function invalidValues(): iterable
    {
        yield ['path', ['name', [], 'simple', false, '/name'], '/name'];
        yield ['path', ['name', (object) [], 'matrix', true, '/name'], '/name'];
        yield ['query', ['name', (object) ['a/b~' => [1]], true, '/name'], '/name/a~1b~0'];
        yield ['query', ['name', [(object) ['nested' => 1]], false, '/name'], '/name/0'];
        yield ['query', ['name', 'a#b', true, '/name', ',', false, 'uri', true], '/name'];
        yield ['cookie', [[1, 2], true, '/cookie'], '/cookie'];
        yield ['scalar', [INF, '/value'], '/value'];
        yield ['part', ['file', new MultipartValue('other', ''), '/file'], '/file'];
        yield ['part', ['file', '', '/file', [], [], ['X-Checksum']], '/file'];
    }

    /**
     * Execute the emitted helper independently of the generator at runtime.
     */
    private function generate(array $methods, bool $bracketedArrays = false): string
    {
        $namespace = __NAMESPACE__ . '\Generated' . hash('xxh128', $this->nameWithDataSet());
        $source = SourceNode::from((object) [], new SourcePointer('/sdk/sdk.php', 'default', '/sdk/api.json'));
        $artifact = (new ParameterGenerator($bracketedArrays))->generate($namespace, $source, ...$methods);
        $code = (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact);
        $path = $this->tempDir . '/Parameters.php';
        $this->files->put($path, $code);
        require $path;

        return $artifact->className();
    }
}
