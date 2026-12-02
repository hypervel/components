<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml\Schema;

use DateTimeImmutable;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Parsing\ParseContext;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\TimestampTag;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class TimestampTagTest extends TestCase
{
    public function testHighPrecisionPayloadsAreValidWithoutBeingInferredFromNativeStrings(): void
    {
        $tag = new TimestampTag;
        $value = $tag->resolve('2001-12-15T00:00:00.123456700Z', new ParseContext(Schema::custom([$tag])));

        $this->assertSame('2001-12-15T00:00:00.1234567Z', $value);
        $tag->validate($value);
        $this->assertFalse($tag->identifies($value));
        $this->assertSame(
            $tag->canonicalKey($value),
            $tag->canonicalKey('2001-12-14T19:00:00.1234567-05:00'),
        );
    }

    public function testNativeDatesRemainThePayloadWhenTheirPrecisionIsExact(): void
    {
        $tag = new TimestampTag;
        $value = $tag->resolve('2001-12-15T00:00:00.123456000Z', new ParseContext(Schema::custom([$tag])));

        $this->assertInstanceOf(DateTimeImmutable::class, $value);
        $this->assertTrue($tag->identifies($value));
        $tag->validate($value);
        $this->assertSame(
            $tag->canonicalKey($value),
            $tag->canonicalKey(new DateTimeImmutable('2001-12-14T19:00:00.123456-05:00')),
        );
    }

    public function testInvalidCalendarFieldsBecomeLocatedResolutionDiagnostics(): void
    {
        $diagnostics = [];
        $context = new ParseContext(Schema::custom([]), range: [2, 12], onError: static function (Diagnostic $diagnostic) use (&$diagnostics): void {
            $diagnostics[] = $diagnostic;
        });

        $this->assertSame('2001-02-29', (new TimestampTag)->resolve('2001-02-29', $context));
        $this->assertTrue($context->failed);
        $this->assertCount(1, $diagnostics);
        $this->assertSame('TAG_RESOLVE_FAILED', $diagnostics[0]->code);
        $this->assertSame([2, 12], $diagnostics[0]->range);
    }

    #[DataProvider('invalidPayloads')]
    public function testRejectsPayloadsOutsideTheTimestampRepresentation(mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tag "tag:yaml.org,2002:timestamp" does not accept');

        (new TimestampTag)->validate($value);
    }

    /**
     * Provide wrong types and text that is not a normalized high-precision timestamp.
     */
    public static function invalidPayloads(): iterable
    {
        yield 'native integer' => [123];
        yield 'invalid timestamp text' => ['2001-02-29'];
        yield 'representable text requires a native date' => ['2001-12-15'];
        yield 'non-normalized precision' => ['2001-12-15T00:00:00.123456700Z'];
    }
}
