<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Closure;
use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\ScalarConversion;
use Hypervel\SdkGenerator\Generation\ScalarConversionKind;
use Hypervel\SdkGenerator\Generation\ScalarConversionResolver;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function count;

class ScalarConversionResolverTest extends TestCase
{
    #[DataProvider('nativeUnions')]
    public function testNativeAlternativesCollapseToOneConversion(array $schema, array $kinds, string $type): void
    {
        $conversions = (new ScalarConversionResolver)->resolve(...$this->prepare($schema));

        $this->assertCount(1, $conversions);
        $this->assertSame(ScalarConversionKind::Native, $conversions[0]->kind);
        $this->assertSame($kinds, $conversions[0]->kinds);
        $this->assertSame($type, $conversions[0]->type->native);
    }

    /**
     * Retain mathematical number semantics and coalesce repeated native conversions.
     */
    public static function nativeUnions(): iterable
    {
        yield [['oneOf' => [['type' => 'integer'], ['type' => 'number']]], ['number'], 'float'];
        yield [['anyOf' => [['type' => 'string'], ['type' => ['boolean', 'null']]]], ['boolean', 'null', 'string'], 'bool|string|null'];
        yield [['anyOf' => [['type' => 'integer'], ['anyOf' => [['type' => 'integer'], ['type' => 'boolean']]]]], ['boolean', 'integer'], 'bool|int'];
    }

    public function testDateConversionOnlyClaimsStringsAndLeavesNullNative(): void
    {
        $conversions = (new ScalarConversionResolver)->resolve(...$this->prepare([
            'type' => ['string', 'integer', 'null'], 'format' => 'date-time',
        ]));

        $this->assertCount(2, $conversions);
        [$date, $native] = $conversions;
        $this->assertSame(ScalarConversionKind::Date, $date->kind);
        $this->assertSame(['string'], $date->kinds);
        $this->assertSame(CarbonImmutable::class, $date->type->native);
        $this->assertSame('date-time', $date->format);
        $this->assertSame(ScalarConversionKind::Native, $native->kind);
        $this->assertSame(['integer', 'null'], $native->kinds);
        $this->assertSame('int|null', $native->type->native);
    }

    public function testNativeContainersRemainOwnedByStructuralConversion(): void
    {
        $conversions = (new ScalarConversionResolver)->resolve(...$this->prepare([
            'type' => ['object', 'array', 'string', 'null'], 'format' => 'date',
            'properties' => ['name' => ['type' => 'string']],
        ]));

        $this->assertSame([['string'], ['null']], array_column($conversions, 'kinds'));
        $this->assertSame([ScalarConversionKind::Date, ScalarConversionKind::Native], array_column($conversions, 'kind'));
        $this->assertSame([], (new ScalarConversionResolver)->resolve(...$this->prepare(['type' => 'object'])));
    }

    public function testIdenticalDateAlternativesShareOneConversion(): void
    {
        $conversions = (new ScalarConversionResolver)->resolve(...$this->prepare([
            'anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'string', 'format' => 'date']],
        ]));

        $this->assertCount(1, $conversions);
        $this->assertSame(ScalarConversionKind::Date, $conversions[0]->kind);
    }

    #[DataProvider('overlappingConverters')]
    public function testOutputOverlapRequiresAnExactMapping(array $schema): void
    {
        $arguments = $this->prepare($schema);

        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('response converters overlap');
        $this->expectExceptionMessage('/components/schemas/Value');
        (new ScalarConversionResolver)->resolve(...$arguments);
    }

    /**
     * Distinguish actual wire overlap from PHP class-based input dispatch.
     */
    public static function overlappingConverters(): iterable
    {
        yield 'date and plain string' => [['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'string']]]];
        yield 'two date formats' => [['anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'string', 'format' => 'date-time']]]];
        yield 'integer enum and number' => [['anyOf' => [['type' => 'integer', 'enum' => [1]], ['type' => 'number']]]];
    }

    public function testInputUnionsKeepDifferentSerializersForRuntimeTypeSelection(): void
    {
        $conversions = (new ScalarConversionResolver)->resolve(...$this->prepare([
            'anyOf' => [['type' => 'string', 'format' => 'date'], ['type' => 'string', 'format' => 'date-time'], ['type' => 'string']],
        ], SchemaDirection::Input));

        $this->assertCount(3, $conversions);
        $this->assertSame(['date', 'date-time', null], array_column($conversions, 'format'));
        $this->assertSame([CarbonImmutable::class, CarbonImmutable::class, 'string'], array_map(static fn (ScalarConversion $conversion): string => $conversion->type->native, $conversions));
    }

    public function testScalarEnumsUseNativeConversionBeforeBuiltInDateFormats(): void
    {
        $conversions = (new ScalarConversionResolver)->resolve(...$this->prepare([
            'type' => 'string', 'format' => 'date', 'enum' => ['2026-01-01'],
        ], configure: static fn (TypeMapping $types) => $types->enum('Value', EnumMode::Scalar)));

        $this->assertCount(1, $conversions);
        $this->assertSame(ScalarConversionKind::Native, $conversions[0]->kind);
        $this->assertSame('string', $conversions[0]->type->native);
    }

    public function testUntypedEnumAlternativesDeriveKindsFromCompletedChildren(): void
    {
        $conversions = (new ScalarConversionResolver)->resolve(...$this->prepare([
            'anyOf' => [['enum' => ['ready']], ['type' => 'integer']],
        ]));

        $this->assertCount(2, $conversions);
        $this->assertSame([ScalarConversionKind::Enum, ScalarConversionKind::Native], array_column($conversions, 'kind'));
        $this->assertSame([['string'], ['integer']], array_column($conversions, 'kinds'));
    }

    public function testIdenticalExternalMethodsShareOneConverter(): void
    {
        $mapping = ExternalType::make(Stringable::class)->providedBy('hypervel/support')
            ->hydrateUsing(Str::class, 'of')->serializeUsing('toString');
        $conversions = (new ScalarConversionResolver)->resolve(...$this->prepare([
            'anyOf' => [['type' => 'string', 'format' => 'external'], ['type' => ['string', 'null'], 'format' => 'external']],
        ], configure: static fn (TypeMapping $types) => $types->format('external', $mapping)));

        $this->assertCount(2, $conversions);
        $this->assertSame(ScalarConversionKind::External, $conversions[0]->kind);
        $this->assertSame(Stringable::class, $conversions[0]->type->native);
        $this->assertSame(['string'], $conversions[0]->kinds);
        $this->assertSame(ScalarConversionKind::Native, $conversions[1]->kind);
        $this->assertSame('null', $conversions[1]->type->native);
    }

    /**
     * Compile actual directional schema uses and supply names for their backed enums.
     */
    private function prepare(array $schema, SchemaDirection $direction = SchemaDirection::Output, ?Closure $configure = null): array
    {
        $layout = $this->packageLayout();
        $content = ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Value']]];
        $operation = ['operationId' => 'value', 'responses' => ['200' => ['description' => 'Value', 'content' => $content]]];

        if ($direction === SchemaDirection::Input) {
            $operation['requestBody'] = ['content' => $content];
            $operation['responses'] = ['204' => ['description' => 'No content']];
        }

        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'Scalar unions', 'version' => '1'],
            'paths' => ['/value' => ['post' => $operation]], 'components' => ['schemas' => ['Value' => $schema]],
        ]);
        $definition = SdkDefinition::make('api.json', 'Test\Sdk');

        if ($configure !== null) {
            $definition->types($configure);
        }

        $configuration = $definition->freeze($layout->definition, $this->files);
        $policies = new TypeSelector($configuration->types);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($configuration, $policies);
        $policies->validate();
        $api = $model->sources['default'];
        $operation = $api->operations[0];
        $use = $direction === SchemaDirection::Input ? $operation->body->schema : $operation->responses->branches[0]->value->path->schema;
        $classes = [];

        foreach ($api->schemas as $key => $node) {
            if ($node->enum?->backingType !== null) {
                $classes[$key] = 'Test\Sdk\Enums\Value' . count($classes);
            }
        }

        return [$api->schemas[$use->key()], $api->schemas, $classes];
    }
}
