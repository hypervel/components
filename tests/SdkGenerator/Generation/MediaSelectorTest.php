<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\MediaSelector;
use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\Model\MediaContent;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function array_reverse;

class MediaSelectorTest extends TestCase
{
    #[DataProvider('selections')]
    public function testConcreteSelectionRespectsPreferencesAndDeclaredParameters(array $declarations, array $preferences, ?string $expected): void
    {
        $selector = new MediaSelector;
        $content = array_map($this->content(...), $declarations);
        $preferences = array_map(MediaType::parse(...), $preferences);

        $this->assertSame($expected, $selector->select($content, $preferences)?->value);
        $this->assertSame($expected, $selector->select(array_reverse($content), $preferences)?->value);
    }

    /**
     * Provide ordinary defaults, wildcard choices and parameter-selected representations.
     */
    public static function selections(): iterable
    {
        yield [['text/plain', 'application/xml', 'application/json'], [], 'application/json'];
        yield [['application/xml', 'multipart/form-data', 'application/x-www-form-urlencoded'], [], 'application/x-www-form-urlencoded'];
        yield [['application/xml', 'multipart/form-data'], [], 'multipart/form-data'];
        yield [['text/plain', 'image/png', 'application/xml'], [], 'application/xml'];
        yield [['image/png', 'text/plain'], [], 'text/plain'];
        yield [['*/*', 'application/pdf'], [], 'application/pdf'];
        yield [['application/json;stream=watch', 'application/json'], [], 'application/json'];
        yield [['application/*', '*/*'], [], null];
        yield [['*/*'], ['application/json'], 'application/json'];
        yield [['application/*'], ['text/plain', 'application/problem+json'], 'application/problem+json'];
        yield [['application/json', 'text/plain'], ['text/plain', 'application/json'], 'text/plain'];
        yield [['application/json;stream=watch'], ['application/json'], null];
        yield [['application/json;stream=watch'], ['application/json;stream=watch;charset=utf-8'], 'application/json;stream=watch;charset=utf-8'];
        yield [['text/plain;charset=utf-8'], ['text/plain;charset=iso-8859-1'], null];
        yield [['application/json'], ['application/*'], 'application/json'];
        yield [['*/*'], ['application/*'], null];
        yield [[], ['application/json'], null];
    }

    public function testMatchingUsesSubtypeSpecificityBeforeParameterCount(): void
    {
        $content = array_map($this->content(...), [
            '*/*;charset=utf-8', 'application/*;charset=utf-8', 'application/json',
        ]);
        $matches = (new MediaSelector)->matching($content, MediaType::parse('application/json;charset=utf-8'));

        $this->assertSame([$content[2]], $matches);
    }

    public function testAmbiguousConcreteChoicesRequireDisambiguation(): void
    {
        $content = array_map($this->content(...), [
            'application/json', 'application/json;stream=watch', 'application/json;profile=example',
        ]);
        $matches = (new MediaSelector)->matching($content, MediaType::parse('application/json;stream=watch;profile=example'));

        $this->assertSame([$content[1], $content[2]], $matches);
        $this->assertSame([], (new MediaSelector)->matching($content, MediaType::parse('text/plain')));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('equally ranked declarations');
        (new MediaSelector)->resolve($content, MediaType::parse('application/json;stream=watch;profile=example'));
    }

    #[DataProvider('responseMatches')]
    public function testSelectedMediaKeepsConcreteBoundsAndExcludedDeclarationPrecedence(array $declarations, ?string $preference, array $accepted, array $rejected, bool $parameters): void
    {
        $selector = new MediaSelector;
        $content = array_map($this->content(...), $declarations);
        $type = $selector->select($content, $preference === null ? [] : [MediaType::parse($preference)]);
        $selection = $selector->resolve($content, $type);

        $this->assertSame($parameters, $selection->hasParameters());

        foreach ($accepted as $actual) {
            $this->assertTrue($selection->matches(MediaType::parse($actual)), "Expected [{$actual}] to match [{$type->value}].");
        }

        foreach ($rejected as $actual) {
            $this->assertFalse($selection->matches(MediaType::parse($actual)), "Expected [{$actual}] not to match [{$type->value}].");
        }

        $reversed = $selector->resolve(array_reverse($content), $type);
        $this->assertSame($selection->excluded, $reversed->excluded);
        $this->assertSame($selection->content, $reversed->content);
    }

    /**
     * Keep unrelated parameters while excluding representations with another contract.
     */
    public static function responseMatches(): iterable
    {
        yield 'watch excluded from ordinary JSON' => [
            ['application/json', 'application/json;stream=watch'], null,
            ['application/json', 'application/json;charset=utf-8'],
            ['application/json;stream=watch', 'application/xml'], true,
        ];
        yield 'selected codec through a range' => [
            ['application/*'], 'application/json',
            ['application/json', 'application/json;charset=utf-8'],
            ['application/xml', 'text/plain'], false,
        ];
        yield 'automatic parameterized choice' => [
            ['application/json;stream=watch', 'application/json;charset=utf-8'], null,
            ['application/json;charset=utf-8', 'application/json;charset=UTF-8;profile=example'],
            ['application/json;stream=watch', 'application/json;charset=utf-8;stream=watch'], true,
        ];
        yield 'explicit watch rejects a tie' => [
            ['application/json;stream=watch', 'application/json;profile=example'], 'application/json;stream=watch',
            ['application/json;stream=watch', 'application/json;stream=watch;charset=utf-8'],
            ['application/json;profile=example', 'application/json;profile=example;stream=watch'], true,
        ];
        yield 'lower-ranked parameters need no matching code' => [
            ['application/json', 'application/*;stream=watch', 'text/plain;charset=utf-8'], null,
            ['application/json', 'application/json;stream=watch'],
            ['text/plain;charset=utf-8'], false,
        ];
    }

    public function testRawRangesKeepTheirBoundsAndMoreSpecificExclusions(): void
    {
        $content = array_map($this->content(...), ['application/*', 'application/json']);
        $selection = (new MediaSelector)->raw($content[0], $content);

        $this->assertTrue($selection->type->isRange());
        $this->assertSame($content[0], $selection->content);
        $this->assertTrue($selection->matches(MediaType::parse('application/pdf')));
        $this->assertTrue($selection->matches(MediaType::parse('application/xml')));
        $this->assertFalse($selection->matches(MediaType::parse('application/json')));
        $this->assertFalse($selection->matches(MediaType::parse('text/plain')));
        $this->assertFalse($selection->hasParameters());
    }

    public function testServedTypeReplacesRepresentationBoundsWithoutChangingSelection(): void
    {
        $content = array_map($this->content(...), ['application/json', 'application/vnd.example.values+json;version=2']);
        $selected = (new MediaSelector)->resolve($content, $content[1]->type);
        $plain = $selected->withServedAs(MediaType::parse('application/json'));
        $parameterized = $plain->withServedAs(MediaType::parse('text/plain'), MediaType::parse('application/json;charset=utf-8'));

        $this->assertSame($content[1], $plain->content);
        $this->assertSame($selected->type, $plain->type);
        $this->assertSame([], $selected->servedAs);
        $this->assertTrue($selected->hasParameters());
        $this->assertFalse($plain->hasParameters());
        $this->assertTrue($plain->matches(MediaType::parse('application/json')));
        $this->assertTrue($parameterized->hasParameters());
        $this->assertTrue($parameterized->matches(MediaType::parse('application/json;charset=UTF-8')));
        $this->assertTrue($parameterized->matches(MediaType::parse('text/plain')));
        $this->assertFalse($parameterized->matches(MediaType::parse('application/json')));
        $this->assertFalse($plain->matches($selected->type));
        $this->assertTrue($parameterized->withServedAs()->matches($selected->type));
        $this->assertFalse($parameterized->withServedAs()->matches(MediaType::parse('text/plain')));
    }

    public function testServedTypesRetainParameterizedExclusions(): void
    {
        $content = array_map($this->content(...), ['application/json', 'application/json;stream=watch']);
        $selection = (new MediaSelector)->resolve($content, $content[0]->type)
            ->withServedAs(MediaType::parse('application/json'), MediaType::parse('text/plain'));

        $this->assertTrue($selection->hasParameters());
        $this->assertTrue($selection->matches(MediaType::parse('application/json;charset=utf-8')));
        $this->assertTrue($selection->matches(MediaType::parse('text/plain')));
        $this->assertFalse($selection->matches(MediaType::parse('application/json;stream=watch')));
        $this->assertFalse($selection->matches(MediaType::parse('application/xml')));
    }

    public function testRawRangePreferencesKeepBothSourceAndConfiguredBounds(): void
    {
        $selector = new MediaSelector;
        $content = array_map($this->content(...), ['*/*;charset=utf-8', 'text/*']);
        $selection = $selector->resolveRaw($content, [MediaType::parse('application/*;version=1')]);

        $this->assertTrue($selection->matches(MediaType::parse('application/pdf;charset=utf-8;version=1')));
        $this->assertFalse($selection->matches(MediaType::parse('application/pdf;version=1')));
        $this->assertFalse($selection->matches(MediaType::parse('application/pdf;charset=utf-8')));
        $this->assertFalse($selection->matches(MediaType::parse('text/plain;charset=utf-8;version=1')));
        $this->assertTrue($selection->hasParameters());
        $this->assertNull($selector->resolveRaw($content, [MediaType::parse('application/json')]));
        $this->assertSame('text/*', $selector->resolveRaw($content)->type->value);
        $this->assertSame('text/*', $selector->resolveRaw(array_reverse($content))->type->value);
    }

    public function testRawRangeChoosesTheMostSpecificCoverAndRejectsAnExcludedIntersection(): void
    {
        $selector = new MediaSelector;
        $content = array_map($this->content(...), ['*/*', 'image/*', 'image/*;profile=thumbnail']);
        $preference = MediaType::parse('image/*;profile=thumbnail');
        $selected = $selector->resolveRaw($content, [$preference]);
        $this->assertSame($content[2], $selected->content);
        $this->assertTrue($selected->matches(MediaType::parse('image/png;profile=thumbnail')));

        $content = array_map($this->content(...), ['image/*;a=1', 'image/*;b=2']);
        $this->assertNull($selector->resolveRaw($content, [MediaType::parse('image/*;a=1;b=2')]));
    }

    public function testUnspecifiedProvenanceDoesNotChangeSelectionOrMatching(): void
    {
        $declared = $this->content('*/*');
        $unspecified = new MediaContent($declared->type, null, null, $declared->rawSource, unspecified: true);
        $selector = new MediaSelector;
        $preference = MediaType::parse('application/json');

        $this->assertSame($selector->select([$declared], [$preference]), $selector->select([$unspecified], [$preference]));
        $this->assertNull($selector->select([$unspecified]));
        $this->assertSame([$unspecified], $selector->matching([$unspecified], $preference));
    }

    /**
     * Build a candidate with ordinary source provenance.
     */
    private function content(string $type): MediaContent
    {
        $location = new SourcePointer('/sdk.php', 'service', '/api.json', '/content');
        $source = new SourceTarget(SourceNode::from((object) [], $location), new SourceAddress('/api.json', '/content'));

        return new MediaContent(MediaType::parse($type), null, null, $source);
    }
}
