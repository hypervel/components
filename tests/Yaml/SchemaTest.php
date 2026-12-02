<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use DateTimeImmutable;
use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\BinaryTag;
use Hypervel\Yaml\Schema\Tags\FloatTag;
use Hypervel\Yaml\Schema\Tags\IntegerTag;
use Hypervel\Yaml\Schema\Tags\MergeTag;
use Hypervel\Yaml\Schema\Tags\StringTag;
use Hypervel\Yaml\Schema\Tags\TimestampTag;
use InvalidArgumentException;

class SchemaTest extends TestCase
{
    public function testFactoriesKeepTheirResolutionRulesSeparate(): void
    {
        $core = Schema::core();
        $json = Schema::json();
        $failsafe = Schema::failsafe();
        $yaml11 = Schema::yaml11();

        $this->assertNull($core->matchScalar('on'));
        $this->assertSame('tag:yaml.org,2002:bool', $yaml11->matchScalar('on')->name());
        $this->assertSame('tag:yaml.org,2002:bool', $core->matchScalar('True')->name());
        $this->assertNull($json->matchScalar('True'));
        $this->assertTrue($json->strictScalars);
        $this->assertNull($failsafe->matchScalar('true'));
        $this->assertNull($failsafe->matchScalar('12'));
        $this->assertSame($failsafe->string(), $failsafe->identify('12'));
        $this->assertInstanceOf(IntegerTag::class, $core->matchScalar('12'));
        $this->assertInstanceOf(FloatTag::class, $core->matchScalar('12.0'));
    }

    public function testNativeInferenceChoosesUnformattedDefinitions(): void
    {
        $schema = Schema::core();

        foreach ([16, BigInteger::fromString('18446744073709551615'), 1.5] as $value) {
            $this->assertNull($schema->identify($value)->format());
        }

        $this->assertSame('HEX', $schema->matchScalar('0xff')->format());
        $this->assertSame('EXP', $schema->matchScalar('1e3')->format());
        $this->assertSame('OCT', $schema->scalar('!!int', 'OCT')->format());
        $this->assertSame($schema->string(), $schema->scalar('!'));
        $this->assertSame($schema->string(), $schema->scalar('!!str'));
    }

    public function testKnownTagsDoNotBecomeImplicitOrMutateTheConfiguredTagList(): void
    {
        $schema = Schema::core();
        $tags = $schema->tags;

        $this->assertInstanceOf(BinaryTag::class, $schema->scalar('!!binary'));
        $this->assertInstanceOf(TimestampTag::class, $schema->scalar('!!timestamp'));
        $this->assertInstanceOf(TimestampTag::class, $schema->identify(new DateTimeImmutable('2026-09-13')));
        $this->assertNull($schema->matchScalar('2026-09-13'));
        $this->assertFalse($schema->isImplicit($schema->scalar('!!timestamp')));
        $this->assertTrue($schema->isImplicit($schema->scalar('!!int')));
        $this->assertTrue($schema->isImplicit($schema->string()));
        $this->assertFalse($schema->isImplicit(Schema::core()->scalar('!!int')));
        $this->assertSame($tags, $schema->tags);
        $without = $schema->withKnownTags(false);
        $this->assertSame([], $without->definitions('!!timestamp'));
        $this->assertNull($without->identify(new DateTimeImmutable('2026-09-13')));
        $this->assertInstanceOf(TimestampTag::class, $schema->scalar('!!timestamp'));
    }

    public function testMergeMatchingIsKeyOnlyAndCanBeDisabledWithoutRemovingExplicitTags(): void
    {
        $original = Schema::core();
        $enabled = $original->withMergeKeys();
        $disabled = $enabled->withMergeKeys(false);

        $this->assertNull($original->matchScalar('<<', atKey: true));
        $this->assertNull($enabled->matchScalar('<<'));
        $this->assertInstanceOf(MergeTag::class, $enabled->matchScalar('<<', atKey: true));
        $this->assertNull($disabled->matchScalar('<<', atKey: true));
        $this->assertInstanceOf(MergeTag::class, $disabled->scalar('!!merge'));
        $this->assertSame($enabled->string(), $enabled->identify('<<'));
        $this->assertTrue($enabled->isImplicit($enabled->scalar('!!merge'), atKey: true));
        $this->assertFalse($enabled->isImplicit($enabled->scalar('!!merge')));
        $this->assertFalse($disabled->isImplicit($disabled->scalar('!!merge'), atKey: true));
    }

    public function testCustomTagsCanBeAppendedOrExplicitlyReordered(): void
    {
        $original = Schema::core();
        $custom = new SchemaWordTag;
        $extended = $original->withTags([$custom]);
        $reordered = $original->withTags(fn (array $tags) => [$custom, ...$tags]);

        $this->assertSame($custom, $extended->scalar('!word'));
        $this->assertSame($original->string(), $extended->identify('word'));
        $this->assertSame($custom, $reordered->identify('word'));
        $this->assertSame($custom, $extended->matchScalar('word'));
        $this->assertTrue($extended->isImplicit($custom));
        $this->assertFalse($original->isImplicit($custom));
        $this->assertNull($original->matchScalar('word'));
        $this->assertSame([], $original->definitions('!word'));
    }

    public function testCompatibilityAndKnownTagChangesRetainTheirOwnConfiguration(): void
    {
        $original = Schema::core();
        $compatibility = Schema::yaml11();
        $configured = $original->withCompatibility($compatibility)->withMergeKeys()->withKnownTags(false);

        $this->assertSame($compatibility, $configured->compatibility);
        $this->assertTrue($configured->mergeKeys);
        $this->assertFalse($configured->knownTags);
        $this->assertNull($original->compatibility);
        $this->assertFalse($original->mergeKeys);
        $this->assertTrue($original->knownTags);
    }

    public function testExplicitLookupRejectsAnUnavailableTagOrFormat(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('format "TIME"');

        Schema::core()->scalar('!!int', 'TIME');
    }

    public function testInvalidTagListsAreRejectedAtTheConfigurationBoundary(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Schema::custom(['not a definition']);
    }
}

class SchemaWordTag extends StringTag
{
    /**
     * Return the test tag's local name.
     */
    public function name(): string
    {
        return '!word';
    }

    /**
     * Enable implicit matching when this tag is configured.
     */
    public function isImplicit(bool $atKey = false): bool
    {
        return true;
    }

    /**
     * Match one spelling without changing the built-in string definition.
     */
    public function matches(string $value): bool
    {
        return $value === 'word';
    }
}
