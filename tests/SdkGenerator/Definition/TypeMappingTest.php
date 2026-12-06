<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use DateTimeImmutable;
use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\EnumRule;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;

class TypeMappingTest extends TestCase
{
    protected array $sources;

    /**
     * Create source paths whose bytes must not be consumed during freezing.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files->put($this->tempDir . '/api.json', 'not JSON');
        $this->files->put($this->tempDir . '/common.yaml', 'not: [YAML');
        $this->sources = [
            'legacy' => OpenApiSource::file('api.json')->key('legacy')->freeze($this->tempDir . '/sdk.php'),
            'current' => OpenApiSource::file('api.json')->key('current')->freeze($this->tempDir . '/sdk.php'),
        ];
    }

    public function testFreezePreservesPoliciesAndSnapshotsMutableValues(): void
    {
        $extension = (object) ['enabled' => true, 'types' => ['string', 'integer']];
        $target = 'Cat';
        $mapping = ['cat' => &$target];
        $builder = (new TypeMapping)
            ->format('uuid', '?string')
            ->extension('x-union', $extension, 'string | int')
            ->schema('LegacyId', 'string', source: 'legacy')
            ->pointer('/properties/id', 'string', source: 'legacy', file: 'common.yaml')
            ->enum('Status', EnumMode::Open)
            ->enum('Status', EnumMode::Scalar, source: 'legacy')
            ->discriminator('Pet', 'kind', $mapping, source: 'current')
            ->dateFormat('Y/m/d')
            ->dateTimeFormat('Y-m-d\TH:i:sP');
        $configuration = $builder->freeze($this->packageLayout('Example\Sdk'), $this->sources);
        $extension->enabled = false;
        $extension->types[] = 'null';
        $target = 'Dog';
        $builder->format('later', 'mixed')->enum('Later', EnumMode::Native)->dateFormat('U');

        $this->assertSame(['pointer', 'schema', 'extension', 'format'], array_column($configuration->rules, 'kind'));
        $this->assertSame($this->tempDir . '/common.yaml', $configuration->rules[0]->file);
        $this->assertSame('legacy', $configuration->rules[0]->source);
        $this->assertSame('int|string', $configuration->rules[2]->type);
        $this->assertEquals((object) ['enabled' => true, 'types' => ['string', 'integer']], $configuration->rules[2]->value->toNative());
        $this->assertSame('null|string', $configuration->rules[3]->type);
        $this->assertEquals([
            new EnumRule('schema', 'Status', EnumMode::Scalar, 'legacy'),
            new EnumRule('schema', 'Status', EnumMode::Open),
        ], $configuration->enums);
        $this->assertSame([['schema' => 'Pet', 'property' => 'kind', 'mapping' => ['cat' => 'Cat'], 'source' => 'current']], $configuration->discriminators);
        $this->assertSame('Y/m/d', $configuration->dateFormat);
        $this->assertSame('Y-m-d\TH:i:sP', $configuration->dateTimeFormat);
    }

    public function testExternalMappingsAreFrozenThroughTheirExistingContract(): void
    {
        $external = ExternalType::make(DateTimeImmutable::class)
            ->hydrateUsing(DateTimeImmutable::class, 'createFromTimestamp')
            ->serializeUsing('getTimestamp');
        $configuration = (new TypeMapping)->format('timestamp', $external)
            ->freeze($this->packageLayout('Example\Sdk'), $this->sources);

        $this->assertInstanceOf(ExternalTypeMapping::class, $configuration->rules[0]->type);
        $this->assertSame(DateTimeImmutable::class, $configuration->rules[0]->type->class);
        $this->assertSame('Y-m-d', $configuration->dateFormat);
        $this->assertSame('Y-m-d\TH:i:s.uP', $configuration->dateTimeFormat);
    }

    public function testExactSelectorsRetainLiteralAsterisksAndEmptyPointerTokens(): void
    {
        $configuration = (new TypeMapping)->schema('Literal*Name', 'array')->pointer('', 'mixed')
            ->pointer('/properties/*/~0~1', 'string')->extension('x-mode', false, 'bool')->extension('x-mode', true, 'int')
            ->freeze($this->packageLayout('Example\Sdk'), $this->sources);

        $this->assertCount(5, $configuration->rules);
        $this->assertSame('', $configuration->rules[0]->selector);
        $this->assertSame('/properties/*/~0~1', $configuration->rules[1]->selector);
        $this->assertSame('Literal*Name', $configuration->rules[2]->selector);
        $this->assertFalse($configuration->rules[3]->value->value);
        $this->assertTrue($configuration->rules[4]->value->value);
    }

    public function testEquivalentFilePathsCannotHideDuplicatePointerRules(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Duplicate type rule');

        (new TypeMapping)->pointer('', 'mixed', file: 'common.yaml')->pointer('', 'mixed', file: $this->tempDir . '/common.yaml')
            ->freeze($this->packageLayout('Example\Sdk'), $this->sources);
    }

    public function testEnumPointersFreezeDocumentAndSourceSpecificityWithoutDecoding(): void
    {
        $configuration = (new TypeMapping)->enum('Status', EnumMode::Native)
            ->enumAt('/properties/status', EnumMode::Open)
            ->enumAt('/properties/status', EnumMode::Scalar, source: 'legacy')
            ->enumAt('/properties/status', EnumMode::Native, file: './common.yaml')
            ->enumAt('', EnumMode::Scalar, file: 'common.yaml', source: 'legacy')
            ->freeze($this->packageLayout(), $this->sources);

        $this->assertSame(['pointer', 'pointer', 'pointer', 'pointer', 'schema'], array_column($configuration->enums, 'kind'));
        $this->assertSame(['', '/properties/status', '/properties/status', '/properties/status', 'Status'], array_column($configuration->enums, 'selector'));
        $this->assertSame($this->tempDir . '/common.yaml', $configuration->enums[0]->file);
        $this->assertSame('legacy', $configuration->enums[0]->source);
    }

    public function testEquivalentPathsCannotHideDuplicateEnumPointers(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Duplicate enum rule');

        (new TypeMapping)->enumAt('', EnumMode::Native, file: 'common.yaml')
            ->enumAt('', EnumMode::Open, file: $this->tempDir . '/common.yaml')
            ->freeze($this->packageLayout(), $this->sources);
    }

    #[DataProvider('invalidPolicies')]
    public function testInvalidPoliciesFailBeforeSourceLoading(TypeMapping $types, string $reason): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($reason);
        $this->expectExceptionMessage($this->tempDir . '/sdk.php');

        $types->freeze($this->packageLayout('Example\Sdk'), $this->sources);
    }

    /**
     * Supply invalid types, scopes and duplicate exact registrations.
     */
    public static function invalidPolicies(): iterable
    {
        yield 'class string' => [(new TypeMapping)->format('uuid', 'Example\Value'), 'bidirectional ExternalType'];
        yield 'object shortcut' => [(new TypeMapping)->schema('Value', 'object'), 'bidirectional ExternalType'];
        yield 'invalid native type' => [(new TypeMapping)->format('number', 'integer'), 'Invalid native mapping'];
        yield 'void' => [(new TypeMapping)->schema('Value', 'void'), 'Invalid native mapping'];
        yield 'duplicate member' => [(new TypeMapping)->schema('Value', 'int|int'), 'Redundant native union'];
        yield 'mixed union' => [(new TypeMapping)->schema('Value', '?mixed'), 'Redundant native union'];
        yield 'missing schema' => [(new TypeMapping)->schema('', 'string'), 'must not be empty'];
        yield 'missing format' => [(new TypeMapping)->format('', 'string'), 'must not be empty'];
        yield 'invalid pointer' => [(new TypeMapping)->pointer('schema', 'string'), 'Invalid type pointer'];
        yield 'invalid escape' => [(new TypeMapping)->pointer('/bad~2', 'string'), 'Invalid type pointer'];
        yield 'invalid extension' => [(new TypeMapping)->extension('nullable', true, 'bool'), 'must start with [x-]'];
        yield 'unknown source' => [(new TypeMapping)->schema('Value', 'string', source: 'typo'), 'Available sources: legacy, current'];
        yield 'missing file' => [(new TypeMapping)->pointer('', 'mixed', file: 'missing.yaml'), 'not a regular file'];
        yield 'duplicate schema' => [(new TypeMapping)->schema('Value', 'int')->schema('Value', 'string'), 'Duplicate type rule'];
        yield 'duplicate format' => [(new TypeMapping)->format('uuid', 'int')->format('uuid', 'string'), 'Duplicate type rule'];
        yield 'duplicate extension' => [(new TypeMapping)->extension('x-options', (object) ['a' => 1, 'b' => 2], 'mixed')->extension('x-options', (object) ['b' => 2, 'a' => 1], 'array'), 'Duplicate type rule'];
        yield 'duplicate enum' => [(new TypeMapping)->enum('Status', EnumMode::Open)->enum('Status', EnumMode::Scalar), 'Duplicate enum rule'];
        yield 'empty enum' => [(new TypeMapping)->enum('', EnumMode::Open), 'schema name'];
        yield 'invalid enum pointer' => [(new TypeMapping)->enumAt('schema', EnumMode::Open), 'Invalid enum pointer'];
        yield 'invalid enum escape' => [(new TypeMapping)->enumAt('/bad~2', EnumMode::Open), 'Invalid enum pointer'];
        yield 'unknown enum source' => [(new TypeMapping)->enumAt('', EnumMode::Open, source: 'typo'), 'not configured'];
        yield 'missing enum file' => [(new TypeMapping)->enumAt('', EnumMode::Open, file: 'missing.yaml'), 'not a regular file'];
        yield 'duplicate discriminator' => [(new TypeMapping)->discriminator('Pet', 'type')->discriminator('Pet', 'kind'), 'Duplicate discriminator rule'];
        yield 'invalid discriminator target' => [(new TypeMapping)->discriminator('Pet', 'kind', ['cat' => 1]), 'must be a schema name or reference'];
        yield 'unknown discriminator source' => [(new TypeMapping)->discriminator('Pet', 'kind', source: 'typo'), 'not configured'];
        yield 'empty date format' => [(new TypeMapping)->dateFormat(''), 'Wire date formats'];
    }
}
