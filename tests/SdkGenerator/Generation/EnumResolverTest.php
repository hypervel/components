<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Closure;
use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\EnumShape;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function json_encode;

class EnumResolverTest extends TestCase
{
    #[DataProvider('largeIntegerEnums')]
    public function testLargeIntegersAreRetainedUnlessAConfiguredEnumNeedsPhpLiterals(string $schema, EnumMode $mode, ?string $expected): void
    {
        $layout = $this->packageLayout();
        $this->files->put($this->tempDir . '/api.json', '{"openapi":"3.1.0","info":{"title":"Large integers","version":"1"},"paths":{"/value":{"get":{"operationId":"getValue","responses":{"200":{"description":"Value","content":{"application/json":{"schema":{"$ref":"#/components/schemas/Value"}}}}}}}},"components":{"schemas":{"Value":' . $schema . '}}}');
        $definition = SdkDefinition::make('api.json', 'Test\Sdk')->types(static fn (TypeMapping $mapping) => $mapping->enum('Value', $mode));
        $configuration = $definition->freeze($layout->definition, $this->files);

        if ($expected === null) {
            $this->expectException(InvalidOpenApiException::class);
            $this->expectExceptionMessage('/components/schemas/Value/enum/0');
            $this->expectExceptionMessage('Backed enums require only strings or representable integers');
        }

        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($configuration, new TypeSelector($configuration->types));
        $api = $model->sources['default'];
        $use = $api->operations[0]->responses->branches[0]->value->path->schema;
        $enum = $api->schemas[$use->key()]->enum;

        $this->assertSame(['integer'], $enum->types);
        $this->assertSame($mode === EnumMode::Scalar ? null : 'int', $enum->backingType);
        $this->assertSame($expected, $enum->values[0]->describe());
    }

    /**
     * Separate exact source metadata from the surviving emitted enum members.
     */
    public static function largeIntegerEnums(): iterable
    {
        $schema = '{"type":"integer","enum":[18446744073709552000]}';
        yield 'native rejects' => [$schema, EnumMode::Native, null];
        yield 'open rejects' => [$schema, EnumMode::Open, null];
        yield 'scalar retains' => [$schema, EnumMode::Scalar, '18446744073709552000'];
        yield 'intersection prunes large member' => ['{"type":"integer","allOf":[{"enum":[18446744073709552000,1]},{"enum":[1]}]}', EnumMode::Native, '1'];
    }

    #[DataProvider('enumShapes')]
    public function testResolvesEffectiveScalarEnums(array $schema, ?EnumMode $mode, array $types, ?string $backing, array $values, string $version = '3.1.0'): void
    {
        $shape = $this->resolve(['Value' => $schema], $mode === null ? null : static fn (TypeMapping $mapping) => $mapping->enum('Value', $mode), $version);

        $this->assertSame($types, $shape->types);
        $this->assertSame($backing, $shape->backingType);
        $this->assertSame($values, array_map(static fn (SourceNode $value) => $value->value, $shape->values));
        $this->assertSame($mode ?? EnumMode::Native, $shape->mode);
    }

    /**
     * Cover backing kinds, integral equality and provider nullable conventions.
     */
    public static function enumShapes(): iterable
    {
        yield 'strings' => [['type' => 'string', 'enum' => ['ready', 'pending']], null, ['string'], 'string', ['ready', 'pending']];
        yield 'integer equality' => [['type' => 'integer', 'enum' => [1.0, 1, 2]], null, ['integer'], 'int', [1.0, 2]];
        yield 'allOf intersection' => [['allOf' => [['enum' => [3, 1, 2]], ['enum' => [1.0, 2, 4]]]], null, ['integer'], 'int', [1, 2]];
        yield 'type filtering' => [['type' => 'string', 'enum' => [1, '1', null, 'ready']], null, ['string'], 'string', ['1', 'ready']];
        yield 'modern nullable without member' => [['type' => ['string', 'null'], 'enum' => ['ready']], null, ['null', 'string'], 'string', ['ready']];
        yield 'legacy nullable without member' => [['type' => 'string', 'nullable' => true, 'enum' => ['ready']], null, ['null', 'string'], 'string', ['ready'], '3.0.3'];
        yield 'untyped null member' => [['enum' => [null, 'ready']], null, ['null', 'string'], 'string', ['ready']];
        yield 'null only' => [['enum' => [null]], null, ['null'], null, []];
        yield 'declared null remains allowed' => [['type' => ['string', 'null'], 'allOf' => [['enum' => ['a']], ['enum' => ['b']]]], null, ['null'], null, []];
        yield 'open integers' => [['enum' => [1, 2]], EnumMode::Open, ['integer'], 'int', [1, 2]];
        yield 'mixed scalar' => [['enum' => [false, 1, '1', 1.5, null]], EnumMode::Scalar, ['boolean', 'null', 'number', 'string'], null, [false, 1, '1', 1.5]];
        yield 'large integer literal' => [['type' => 'integer', 'enum' => [PHP_INT_MAX]], null, ['integer'], 'int', [PHP_INT_MAX]];
        yield 'safe integral float' => [['enum' => [9_007_199_254_740_991.0]], null, ['integer'], 'int', [9_007_199_254_740_991.0]];
        yield 'unsafe float stays number' => [['enum' => [9_007_199_254_740_992.0]], EnumMode::Scalar, ['number'], null, [9_007_199_254_740_992.0]];
        yield 'enum precedes date' => [['type' => 'string', 'format' => 'date', 'enum' => ['2026-01-01']], null, ['string'], 'string', ['2026-01-01']];
    }

    public function testNamedRootPolicyWinsThroughReferencesWithoutDependingOnAllOfOrder(): void
    {
        foreach ([['Left', 'Right'], ['Right', 'Left']] as $order) {
            $shape = $this->resolve([
                'Value' => ['allOf' => array_map(static fn (string $name): array => ['$ref' => '#/components/schemas/' . $name], $order)],
                'Left' => ['type' => 'string', 'enum' => ['ready', 'pending']],
                'Right' => ['type' => 'string', 'enum' => ['ready']],
            ], static fn (TypeMapping $mapping) => $mapping
                ->enum('Value', EnumMode::Open)
                ->enum('Left', EnumMode::Native)
                ->enum('Right', EnumMode::Scalar));

            $this->assertSame(EnumMode::Open, $shape->mode);
            $this->assertSame(['ready'], array_column($shape->values, 'value'));
        }
    }

    #[DataProvider('defaultEnumModes')]
    public function testDefaultEnumModePreservesExplicitAndNonEnumPolicies(array $schema, EnumMode $default, ?EnumMode $explicit, EnumMode $expected): void
    {
        $shape = $this->resolve([
            'Value' => ['$ref' => '#/components/schemas/Target'],
            'Target' => $schema,
        ], static function (TypeMapping $mapping) use ($default, $explicit): void {
            $mapping->defaultEnumMode($default);

            if ($explicit !== null) {
                $mapping->enum('Target', $explicit);
            }
        });

        $this->assertSame($expected, $shape->mode);
        $this->assertSame(['ready'], array_column($shape->values, 'value'));
        $this->assertSame($expected === EnumMode::Scalar ? null : 'string', $shape->backingType);
    }

    /**
     * Keep explicit policies and specialized defaults ahead of the ordinary enum fallback.
     */
    public static function defaultEnumModes(): iterable
    {
        yield 'open fallback' => [['enum' => ['ready']], EnumMode::Open, null, EnumMode::Open];
        yield 'scalar fallback' => [['enum' => ['ready']], EnumMode::Scalar, null, EnumMode::Scalar];
        yield 'explicit native target' => [['enum' => ['ready']], EnumMode::Open, EnumMode::Native, EnumMode::Native];
        yield 'explicit scalar target' => [['enum' => ['ready']], EnumMode::Open, EnumMode::Scalar, EnumMode::Scalar];
        yield 'constant stays scalar' => [['const' => 'ready'], EnumMode::Open, null, EnumMode::Scalar];
        yield 'extensible stays open' => [['type' => 'string', 'x-extensible-enum' => ['ready']], EnumMode::Native, null, EnumMode::Open];
        yield 'enclosing enum reduction' => [['enum' => ['ready'], 'oneOf' => [['enum' => ['ready']]]], EnumMode::Open, null, EnumMode::Open];
    }

    #[DataProvider('constantShapes')]
    public function testScalarConstantsContributeToConversionWithoutRequiringAnEnum(array $schema, ?EnumMode $mode, array $types, ?string $backing, array $values, EnumMode $expectedMode): void
    {
        $shape = $this->resolve(['Value' => $schema], $mode === null ? null : static fn (TypeMapping $mapping) => $mapping->enum('Value', $mode));

        $this->assertSame($types, $shape->types);
        $this->assertSame($backing, $shape->backingType);
        $this->assertSame($values, array_column($shape->values, 'value'));
        $this->assertSame($expectedMode, $shape->mode);
    }

    /**
     * Infer scalar kinds and intersect literals without generating singleton enums by default.
     */
    public static function constantShapes(): iterable
    {
        yield 'string' => [['const' => 'manual'], null, ['string'], null, ['manual'], EnumMode::Scalar];
        yield 'boolean' => [['const' => false], null, ['boolean'], null, [false], EnumMode::Scalar];
        yield 'fraction' => [['const' => 1.5], null, ['number'], null, [1.5], EnumMode::Scalar];
        yield 'null' => [['const' => null], null, ['null'], null, [], EnumMode::Scalar];
        yield 'native override' => [['const' => 'manual'], EnumMode::Native, ['string'], 'string', ['manual'], EnumMode::Native];
        yield 'enum intersection' => [['allOf' => [['enum' => ['manual', 'dynamic']], ['const' => 'manual']]], null, ['string'], 'string', ['manual'], EnumMode::Native];
        yield 'integral identity' => [['allOf' => [['enum' => [1, 2]], ['const' => 1.0]]], null, ['integer'], 'int', [1], EnumMode::Native];
        yield 'optional nullable allowance' => [['type' => ['string', 'null'], 'const' => 'manual'], null, ['null', 'string'], null, ['manual'], EnumMode::Scalar];
    }

    public function testConstantConstraintsSurviveTransparentReferenceChecks(): void
    {
        $shape = $this->resolve([
            'Value' => ['$ref' => '#/components/schemas/Choices', 'const' => 'manual'],
            'Choices' => ['enum' => ['manual', 'dynamic']],
        ]);

        $this->assertSame(['manual'], array_column($shape->values, 'value'));
        $this->assertSame(EnumMode::Native, $shape->mode);
        $this->assertNull($this->resolve(['Value' => ['type' => 'string', 'const' => 'manual']], version: '3.0.3'));
        $this->assertNull($this->resolve(['Value' => ['type' => 'object', 'const' => (object) ['id' => 1]]]));
    }

    #[DataProvider('finiteUnions')]
    public function testFiniteAlternativeEnumsUseExactlyOneOrAnyArm(string $kind, array $members, array $expected, bool $nullable = false, ?array $enclosing = null): void
    {
        $schema = [
            'type' => $nullable ? ['string', 'null'] : 'string',
            $kind => array_map(static fn (array $values): array => ['enum' => $values], $members),
        ];

        if ($enclosing !== null) {
            $schema['enum'] = $enclosing;
        }

        $shape = $this->resolve(['Value' => $schema], $enclosing === null ? null : static fn (TypeMapping $mapping) => $mapping->enum('Value', EnumMode::Open));

        $this->assertSame($enclosing === null ? EnumMode::Native : EnumMode::Open, $shape->mode);
        $this->assertTrue($shape->closed);
        $this->assertSame($expected, array_column($shape->values, 'value'));
        $this->assertSame($expected === [] ? null : 'string', $shape->backingType);
        $this->assertSame($nullable ? ($expected === [] ? ['null'] : ['null', 'string']) : ['string'], $shape->types);
    }

    /**
     * Count canonical values once per source arm, not once per distinct graph node or by parity.
     */
    public static function finiteUnions(): iterable
    {
        yield 'anyOf union' => ['anyOf', [['c', 'a'], ['b', 'a']], ['a', 'b', 'c']];
        yield 'oneOf subtraction' => ['oneOf', [['a', 'b'], ['b', 'c']], ['a', 'c']];
        yield 'three matches do not mean one' => ['oneOf', [['shared', 'a'], ['shared', 'b'], ['shared', 'c']], ['a', 'b', 'c']];
        yield 'duplicates within an arm' => ['oneOf', [['a', 'a'], ['b']], ['a', 'b']];
        yield 'nullable allowance' => ['oneOf', [['a'], ['a']], [], true];
        yield 'enclosing open oneOf' => ['oneOf', [['a'], ['b']], ['a', 'b'], false, ['a', 'b']];
        yield 'enclosing open anyOf intersection' => ['anyOf', [['a', 'b'], ['b', 'c']], ['a', 'b'], false, ['a', 'b']];
        yield 'enclosing open oneOf subtraction' => ['oneOf', [['a', 'b'], ['b', 'c']], ['a', 'c'], false, ['a', 'b', 'c']];
    }

    public function testFiniteUnionsCountOnlyIndependentlyNullableArms(): void
    {
        $arms = [['enum' => ['a', null]], ['enum' => ['b', null]]];

        foreach (['oneOf' => ['string'], 'anyOf' => ['null', 'string']] as $kind => $types) {
            $shape = $this->resolve(['Value' => ['type' => ['string', 'null'], $kind => $arms]]);
            $this->assertSame($types, $shape->types);
            $this->assertSame(['a', 'b'], array_column($shape->values, 'value'));
        }

        $nonNull = [['enum' => ['a']], ['enum' => ['b']]];
        foreach ([$nonNull, [['anyOf' => $nonNull]]] as $group) {
            $shape = $this->resolve(['Value' => ['type' => ['string', 'null'], 'oneOf' => [...$group, ['enum' => ['c', null]]]]]);
            $this->assertSame(['null', 'string'], $shape->types);
            $this->assertSame(['a', 'b', 'c'], array_column($shape->values, 'value'));
        }
    }

    public function testNestedNamedEnumsRetainParentConstraintsAndIntegerEquality(): void
    {
        $shape = $this->resolve([
            'Value' => ['type' => 'integer', 'enum' => [1, 2, 3], 'oneOf' => [
                ['$ref' => '#/components/schemas/Pair'],
                ['enum' => [1.0]],
            ]],
            'Pair' => ['anyOf' => [
                ['enum' => [1, 2]],
                ['enum' => [2.0, 4]],
            ]],
        ]);

        $this->assertSame('int', $shape->backingType);
        $this->assertSame([2], array_column($shape->values, 'value'));
    }

    public function testAnEmptyExactOneOfRetainsTheImpossibleEnumError(): void
    {
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('enum sets and effective types accept no value');
        $this->resolve(['Value' => ['type' => 'string', 'oneOf' => [['enum' => ['a']], ['enum' => ['a']]]]]);
    }

    #[DataProvider('enumOrdering')]
    public function testEnumKindsAndEmptyArmsAreResolvedBeforeFollowingValueChildren(array $schema, array $expected): void
    {
        $shape = $this->resolve(['Value' => $schema]);

        $this->assertSame(['string'], $shape->types);
        $this->assertSame($expected, array_column($shape->values, 'value'));
    }

    /**
     * Resolve scalar sets without an explicit type and discard impossible alternative uses.
     */
    public static function enumOrdering(): iterable
    {
        yield 'untyped alternatives' => [['anyOf' => [['enum' => ['a']], ['enum' => ['b']]]], ['a', 'b']];
        yield 'empty specialized arm' => [['type' => 'string', 'enum' => ['a'], 'anyOf' => [['enum' => ['a']], ['enum' => ['b']]]], ['a']];
        yield 'mixed union loses its empty arm' => [['enum' => ['a'], 'anyOf' => [['enum' => ['a']], ['type' => 'integer']]], ['a']];
        yield 'irrelevant object child' => [['enum' => ['a'], 'properties' => ['unused' => ['$ref' => 'missing.json']]], ['a']];
        yield 'irrelevant list child' => [['enum' => ['a'], 'items' => ['$ref' => 'missing.json']], ['a']];
        yield 'irrelevant object alternative' => [['enum' => ['a'], 'anyOf' => [
            ['type' => 'object', 'properties' => ['unused' => ['$ref' => 'missing.json']]],
            ['type' => 'string'],
        ]], ['a']];
        yield 'nested alternatives' => [['anyOf' => [['oneOf' => [['enum' => ['a', 'b']], ['enum' => ['b']]]], ['enum' => ['c']]]], ['a', 'c']];
    }

    #[DataProvider('nonReducibleModes')]
    public function testAlternativeReductionDoesNotRewriteEnumPolicies(EnumMode $mode, bool $both = false): void
    {
        $shape = $this->resolve([
            'Value' => ['type' => 'string', 'anyOf' => [
                ['$ref' => '#/components/schemas/Left'], ['$ref' => '#/components/schemas/Right'],
            ]],
            'Left' => ['enum' => ['a']],
            'Right' => ['enum' => ['b']],
        ], static function (TypeMapping $mapping) use ($mode, $both): void {
            $mapping->enum('Left', $mode);

            if ($both) {
                $mapping->enum('Right', $mode);
            }
        });

        $this->assertNull($shape);
    }

    /**
     * Preserve open and scalar conversion instead of treating them as closed membership.
     */
    public static function nonReducibleModes(): iterable
    {
        yield [EnumMode::Open];
        yield [EnumMode::Scalar];
        yield [EnumMode::Open, true];
    }

    public function testOccurrencePolicyWinsOverReferencedNamedPolicyAndCountsBoth(): void
    {
        $shape = $this->resolve(['Value' => ['enum' => ['ready']]], static fn (TypeMapping $mapping) => $mapping
            ->enum('Value', EnumMode::Native)
            ->enumAt('/paths/~1value/get/responses/200/content/application~1json/schema', EnumMode::Scalar));

        $this->assertSame(EnumMode::Scalar, $shape->mode);
    }

    public function testConflictingContributorsNeedAnEnclosingMode(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('Conflicting enum modes');

        $this->resolve([
            'Value' => ['allOf' => [['$ref' => '#/components/schemas/Left'], ['$ref' => '#/components/schemas/Right']]],
            'Left' => ['enum' => ['ready']],
            'Right' => ['enum' => ['ready']],
        ], static fn (TypeMapping $mapping) => $mapping->defaultEnumMode(EnumMode::Scalar)->enum('Left', EnumMode::Native)->enum('Right', EnumMode::Open));
    }

    public function testEqualContributorModesAgree(): void
    {
        $shape = $this->resolve([
            'Value' => ['allOf' => [['$ref' => '#/components/schemas/Left'], ['$ref' => '#/components/schemas/Right']]],
            'Left' => ['enum' => ['ready', 'pending']],
            'Right' => ['enum' => ['ready']],
        ], static fn (TypeMapping $mapping) => $mapping->enum('Left', EnumMode::Open)->enum('Right', EnumMode::Open));

        $this->assertSame(EnumMode::Open, $shape->mode);
        $this->assertStringEndsWith('/components/schemas/Left/enum/0', $shape->values[0]->location->pointer);
    }

    public function testExtensibleHintsCombineAndDefaultToOpen(): void
    {
        $shape = $this->resolve(['Value' => ['type' => 'string', 'allOf' => [
            ['x-extensible-enum' => ['ready', 'pending']],
            ['x-extensible-enum' => ['ready', 'done']],
        ]]]);

        $this->assertSame(EnumMode::Open, $shape->mode);
        $this->assertSame(['ready', 'pending', 'done'], array_column($shape->values, 'value'));
    }

    public function testClosedSetsIgnoreEvenMalformedExtensibleHints(): void
    {
        $shape = $this->resolve(['Value' => ['enum' => ['ready'], 'x-extensible-enum' => false]]);

        $this->assertSame(EnumMode::Native, $shape->mode);
        $this->assertSame(['ready'], array_column($shape->values, 'value'));
    }

    public function testExtensibleHintsFollowVersionSpecificReferenceSiblingSemantics(): void
    {
        $schemas = [
            'Value' => ['$ref' => '#/components/schemas/Target', 'x-extensible-enum' => ['ready']],
            'Target' => ['type' => 'string'],
        ];

        $this->assertNull($this->resolve($schemas, version: '3.0.3'));
        $this->assertSame(['ready'], array_column($this->resolve($schemas)->values, 'value'));
    }

    public function testReferenceCyclesDoNotLoseTheEnclosingEnumPolicy(): void
    {
        $shape = $this->resolve([
            'Value' => ['$ref' => '#/components/schemas/Target'],
            'Target' => ['$ref' => '#/components/schemas/Value', 'type' => 'string', 'enum' => ['ready']],
        ], static fn (TypeMapping $mapping) => $mapping->enum('Value', EnumMode::Open));

        $this->assertSame(EnumMode::Open, $shape->mode);
        $this->assertSame(['ready'], array_column($shape->values, 'value'));
    }

    public function testTypeMappingReplacesEnumConversion(): void
    {
        $this->assertNull($this->resolve(['Value' => ['type' => 'string', 'enum' => ['ready']]], static fn (TypeMapping $mapping) => $mapping->schema('Value', 'int')));
    }

    public function testPolicyInsideReplacedEnumRemainsStale(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible');

        $this->resolve(['Value' => ['enum' => ['ready']]], static fn (TypeMapping $mapping) => $mapping->schema('Value', 'string')->enum('Value', EnumMode::Open));
    }

    public function testNoEnumDoesNotConsumeAnEnumPolicy(): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible');

        $this->resolve(['Value' => ['type' => 'string']], static fn (TypeMapping $mapping) => $mapping->enum('Value', EnumMode::Open));
    }

    #[DataProvider('invalidEnums')]
    public function testRejectsUnrepresentableEnumsAtTheirSource(array $schema, ?EnumMode $mode, string $reason, string $pointer): void
    {
        try {
            $this->resolve(['Value' => $schema], $mode === null ? null : static fn (TypeMapping $mapping) => $mapping->enum('Value', $mode));
        } catch (InvalidOpenApiException $exception) {
            $this->assertStringContainsString($reason, $exception->getMessage());
            $this->assertStringEndsWith($pointer, $exception->location->pointer);

            return;
        }

        $this->fail('An unrepresentable enum was accepted.');
    }

    /**
     * Keep source failures distinct from configuration conflicts and stale policies.
     */
    public static function invalidEnums(): iterable
    {
        yield 'disjoint sets' => [['allOf' => [['enum' => ['a']], ['enum' => ['b']]]], null, 'accept no value', '/schema'];
        yield 'constant outside enum' => [['enum' => ['a'], 'const' => 'b'], null, 'accept no value', '/schema'];
        yield 'constant outside type' => [['type' => 'integer', 'const' => 'a'], null, 'accept no value', '/schema'];
        yield 'null does not override type' => [['type' => 'string', 'enum' => [null]], null, 'accept no value', '/schema'];
        yield 'boolean native' => [['enum' => [true]], null, 'Backed enums', '/schema'];
        yield 'fractional open' => [['enum' => [1.5]], EnumMode::Open, 'Backed enums', '/schema'];
        yield 'mixed native' => [['enum' => [1, '1']], null, 'Backed enums', '/schema'];
        yield 'object scalar' => [['enum' => [(object) ['id' => 1]]], EnumMode::Scalar, 'Container-valued', '/components/schemas/Value/enum/0'];
        yield 'empty hints' => [['x-extensible-enum' => []], null, 'non-empty list of strings', '/components/schemas/Value/x-extensible-enum'];
        yield 'numeric hints' => [['x-extensible-enum' => [1]], null, 'non-empty list of strings', '/components/schemas/Value/x-extensible-enum'];
        yield 'incompatible hints' => [['type' => 'integer', 'x-extensible-enum' => ['ready']], null, 'string-compatible', '/components/schemas/Value/x-extensible-enum'];
    }

    /**
     * Exercise real references, graph compilation and policy eligibility together.
     */
    private function resolve(array $schemas, ?Closure $configure = null, string $version = '3.1.0'): ?EnumShape
    {
        $layout = $this->packageLayout();
        $this->files->put($this->tempDir . '/api.json', json_encode([
            'openapi' => $version,
            'info' => ['title' => 'Enums', 'version' => '1'],
            'paths' => ['/value' => ['get' => ['operationId' => 'getValue', 'responses' => ['200' => [
                'description' => 'Value',
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Value']]],
            ]]]]],
            'components' => ['schemas' => $schemas],
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $definition = SdkDefinition::make('api.json', 'Test\Sdk');

        if ($configure !== null) {
            $definition->types($configure);
        }

        $configuration = $definition->freeze($layout->definition, $this->files);
        $policies = new TypeSelector($configuration->types);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($configuration, $policies);
        $policies->validate();
        $api = $model->sources['default'];
        $use = $api->operations[0]->responses->branches[0]->value->path->schema;

        return $api->schemas[$use->key()]->enum;
    }
}
