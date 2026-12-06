<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Parsing;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Parsing\Directives;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_reverse;
use function rawurlencode;
use function str_repeat;

class DirectivesTest extends TestCase
{
    public function testYaml12ResetsDirectivesBetweenDocuments(): void
    {
        $stream = new Directives;
        $this->addDirective($stream, '%YAML 1.2');
        $this->addDirective($stream, '%TAG !e! tag:example.com,2000:');
        $first = $stream->forDocument();
        $second = $stream->forDocument();

        $this->assertTrue($first->explicitVersion);
        $this->assertSame('tag:example.com,2000:', $first->tags['!e!']);
        $this->assertFalse($second->explicitVersion);
        $this->assertSame(Version::Yaml12, $second->version);
        $this->assertArrayNotHasKey('!e!', $second->tags);
    }

    public function testYaml11InheritsDirectivesUntilAnyNewDirective(): void
    {
        $stream = new Directives(Version::Yaml11);
        $this->addDirective($stream, '%YAML 1.1');
        $this->addDirective($stream, '%TAG ! !workflow:');
        $first = $stream->forDocument();
        $inherited = $stream->forDocument();

        $this->assertSame($first->tags, $inherited->tags);
        $this->assertTrue($inherited->explicitVersion);

        $this->addDirective($stream, '%TAG !e! tag:example.com,2000:');
        $reset = $stream->forDocument();

        $this->assertSame(Version::Yaml11, $reset->version);
        $this->assertFalse($reset->explicitVersion);
        $this->assertSame('!', $reset->tags['!']);
        $this->assertArrayHasKey('!e!', $reset->tags);

        $this->addDirective($stream, '%YAML 1.2');
        $this->assertSame(Version::Yaml12, $stream->forDocument()->version);
        $this->assertArrayNotHasKey('!e!', $stream->forDocument()->tags);
    }

    public function testUnknownDirectiveAlsoResetsInheritedYaml11Settings(): void
    {
        $stream = new Directives(Version::Yaml11, ['!' => '!workflow:']);
        $stream->forDocument();
        $warnings = [];
        $stream->add('%FUTURE option', static function (int $offset, string $message, bool $warning) use (&$warnings): void {
            $warnings[] = $warning;
        });

        $this->assertSame([true], $warnings);
        $this->assertSame('!', $stream->forDocument()->tags['!']);
    }

    #[DataProvider('repeatedDirectives')]
    public function testRejectsDuplicateDeclarationsWithinOneDocument(string $line): void
    {
        $stream = new Directives;
        $this->addDirective($stream, $line);
        $errors = [];
        $success = $stream->add($line, static function (int $offset, string $message, bool $warning) use (&$errors): void {
            $errors[] = [$offset, $warning];
        });

        $this->assertFalse($success);
        $this->assertSame([[0, false]], $errors);

        $stream->forDocument();
        $this->addDirective($stream, $line);
    }

    /**
     * Provide declarations whose repetition is an error even when unchanged.
     */
    public static function repeatedDirectives(): iterable
    {
        yield ['%YAML 1.1'];
        yield ['%YAML 1.2'];
        yield ['%TAG !! tag:example.com,2000:'];
    }

    #[DataProvider('invalidDirectives')]
    public function testReportsMalformedOrUnsupportedDirectives(string $line, bool $warning): void
    {
        $directives = new Directives(Version::Yaml11);
        $diagnostics = [];
        $success = $directives->add($line, static function (int $offset, string $message, bool $isWarning) use (&$diagnostics): void {
            $diagnostics[] = $isWarning;
        });

        $this->assertFalse($success);
        $this->assertSame([$warning], $diagnostics);

        if ($line === '%YAML 1.3') {
            $this->assertSame(Version::Yaml12, $directives->version);
        }
    }

    /**
     * Provide malformed directives and unsupported versions.
     */
    public static function invalidDirectives(): iterable
    {
        yield ['%YAML', false];
        yield ['%YAML 1.2 extra', false];
        yield ['%YAML next', false];
        yield ['%YAML 2.0', false];
        yield ['%YAML 1.0', false];
        yield ['%YAML 1.3', true];
        yield ['%TAG', false];
        yield ['%TAG !e!', false];
        yield ['%TAG !e! tag:example: extra', false];
        yield ['%TAG !bad_name! tag:example:', false];
        yield ['%TAG bad tag:example:', false];
        yield ['%TAG !e! tag:example:%', false];
        yield ['%TAG !e! tag:example:%FF', false];
        yield ['%TAG !e! tag:example:{', false];
        yield ['%FUTURE option', true];
    }

    public function testDiagnosticMessagesDoNotEmbedInputTokens(): void
    {
        $directives = new Directives;
        $messages = [];
        $onError = static function (int $offset, string $message, bool $warning) use (&$messages): void {
            $messages[] = $message;
        };

        $directives->add('%YAML ' . str_repeat('9', 1024) . '.0', $onError);
        $directives->add('%' . str_repeat('FUTURE', 1024), $onError);
        $directives->resolveTag('!' . str_repeat('handle', 1024) . '!value', static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        $this->assertSame(['Unsupported YAML version.', 'Unknown directive.', 'Undefined tag handle.'], $messages);
    }

    public function testDirectiveCopiesPreserveMarkersAndOwnTheirTagMap(): void
    {
        $original = new Directives;
        $original->explicitVersion = true;
        $original->documentStart = true;
        $original->documentEnd = true;
        $original->setTag('!e!', 'tag:example:');
        $copy = $original->copy();
        $copy->setTag('!e!', 'tag:other:');
        $copy->version = Version::Yaml11;

        $this->assertTrue($copy->explicitVersion);
        $this->assertTrue($copy->documentStart);
        $this->assertTrue($copy->documentEnd);
        $this->assertSame('tag:example:', $original->tags['!e!']);
        $this->assertSame(Version::Yaml12, $original->version);
    }

    #[DataProvider('tagSpellings')]
    public function testTagFormsShareDecodedIdentityAndRoundTrip(string $source, string $expected, array $tags): void
    {
        $directives = new Directives(tags: $tags);
        $onError = fn (string $message) => $this->fail($message);

        $this->assertSame($expected, $directives->resolveTag($source, $onError));
        $emitted = $directives->formatTag($expected);
        $this->assertSame($expected, $directives->resolveTag($emitted, $onError));
    }

    /**
     * Provide equivalent local, shorthand and verbatim tag spellings.
     */
    public static function tagSpellings(): iterable
    {
        yield 'non-specific' => ['!', '!', []];
        yield 'standard tag' => ['!!str', 'tag:yaml.org,2002:str', []];
        yield 'default local escape' => ['!foo%21', '!foo!', []];
        yield 'explicit local prefix' => ['!foo%21', '!foo!', ['!' => '!']];
        yield 'verbatim local escape' => ['!<!foo%21>', '!foo!', []];
        yield 'verbatim secondary-looking local tag' => ['!<!!>', '!!', []];
        yield 'verbatim percent escape' => ['!<tag:example:foo%2521>', 'tag:example:foo%21', []];
        yield 'named percent escape' => ['!e!foo%2521', 'tag:example:foo%21', ['!e!' => 'tag:example:']];
        yield 'literal percent followed by hex digits' => ['!e!foo%25bar', 'tag:example:foo%bar', ['!e!' => 'tag:example:']];
        yield 'literal plus' => ['!e!foo+bar', 'tag:example:foo+bar', ['!e!' => 'tag:example:']];
        yield 'UTF-8 suffix' => ['!e!caf%C3%A9', "tag:example:caf\u{00E9}", ['!e!' => 'tag:example:']];
        yield 'escaped whitespace and delimiters' => ['!<tag:example:foo%20%5B%5D%7B%7D%2C%21>', 'tag:example:foo []{},!', ['!e!' => 'tag:example:']];
        yield 'overridden primary handle' => ['!<!Ref>', '!Ref', ['!' => 'tag:example:']];
        yield 'empty suffix fallback' => ['!<tag:yaml.org,2002:>', 'tag:yaml.org,2002:', []];
    }

    public function testDecodesAndEmitsDirectivePrefixesExactlyOnce(): void
    {
        $directives = new Directives;
        $this->addDirective($directives, '%TAG !e! tag:example:foo%2521');
        $onError = fn (string $message) => $this->fail($message);

        $this->assertSame('tag:example:foo%21', $directives->tags['!e!']);
        $this->assertSame('tag:example:foo%21bar', $directives->resolveTag('!e!bar', $onError));
        $this->assertSame('%TAG !e! tag:example:foo%2521', $directives->toYaml());
    }

    #[DataProvider('escapedPrefixStarts')]
    public function testDirectivePrefixesEscapeTheirLeadingDelimiter(string $first): void
    {
        $encoded = '%TAG !e! ' . rawurlencode($first) . 'part#end';
        $directives = new Directives;
        $this->addDirective($directives, $encoded);
        $this->assertSame($first . 'part#end', $directives->tags['!e!']);
        $this->assertSame($encoded, $directives->toYaml());

        if ($first !== '#') {
            $this->assertFalse((new Directives)->add('%TAG !e! ' . $first . 'part', static function (): void {}));
        }
    }

    /**
     * Provide characters that must be escaped at the beginning of a directive prefix.
     */
    public static function escapedPrefixStarts(): iterable
    {
        foreach (['#', ',', '[', ']'] as $first) {
            yield [$first];
        }
    }

    #[DataProvider('invalidTags')]
    public function testRejectsMalformedTagSpellings(string $source): void
    {
        $errors = [];
        $value = (new Directives)->resolveTag($source, static function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        $this->assertNull($value);
        $this->assertCount(1, $errors);
    }

    /**
     * Provide invalid handles, tag characters and encoded bytes.
     */
    public static function invalidTags(): iterable
    {
        foreach (['', 'str', '!<tag:example:', '!<>', '!<!>', '!<%21>', '!<tag:example:%>', '!<tag:example:%FF>', '!<tag:example:%C3>', '!<tag:example:{>', '!bad_name!value', '!missing!value', '!!', '!foo,bar', '!foo[bar]', '!foo%2', '!foo%GG'] as $source) {
            yield [$source];
        }
    }

    public function testSelectsTheLongestApplicablePrefixRegardlessOfDeclarationOrder(): void
    {
        $tags = ['!general!' => 'tag:example:', '!specific!' => 'tag:example:app/'];

        foreach ([$tags, array_reverse($tags, true)] as $order) {
            $directives = new Directives(tags: $order);

            $this->assertSame('!specific!value', $directives->formatTag('tag:example:app/value'));
        }
    }

    public function testEmitsOnlyRequestedDirectivePrefixes(): void
    {
        $directives = new Directives(tags: ['!used!' => 'tag:used:', '!unused!' => 'tag:unused:']);
        $directives->explicitVersion = true;

        $this->assertSame("%YAML 1.2\n%TAG !used! tag:used:", $directives->toYaml(['tag:used:value']));
    }

    public function testRejectsInvalidUtf8InProgrammaticallyCreatedTags(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Directives)->formatTag("!invalid\xFF");
    }

    /**
     * Apply a directive that must not produce diagnostics.
     */
    private function addDirective(Directives $directives, string $line): void
    {
        $this->assertTrue($directives->add($line, fn (int $offset, string $message, bool $warning) => $this->fail($message)));
    }
}
