<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use Closure;
use Hypervel\Data\Optional;
use Hypervel\Saloon\Contracts\DataObjects\WithResponse;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\Traits\Responses\HasResponse;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\Artifacts\DataGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\EnumGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\WireGenerator;
use Hypervel\SdkGenerator\Generation\ExtensionMerger;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\Generation\PhpTypeResolver;
use Hypervel\SdkGenerator\Generation\ScalarConversionResolver;
use Hypervel\SdkGenerator\Generation\SchemaClassRegistry;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\SdkGenerator\Generation\Artifacts\SubclassTag\Data\FirstInput as SubclassCase;
use Hypervel\Tests\SdkGenerator\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Nette\PhpGenerator\PhpNamespace;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use stdClass;

use function array_fill;
use function array_unique;
use function dirname;
use function json_decode;
use function json_encode;
use function property_exists;
use function substr_count;
use function ucfirst;

class DataGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    public function testGeneratedDtosPreservePresenceLiteralKeysAndNestedValues(): void
    {
        [$codec, $context] = $this->generate('Presence', [
            'Value' => ['type' => 'object', 'required' => ['id', 'nullable', 'child'], 'properties' => [
                'id' => ['type' => 'integer'],
                'nullable' => ['type' => ['string', 'null']],
                'display.name' => ['type' => 'string'],
                'child' => ['$ref' => '#/components/schemas/Child'],
            ], 'additionalProperties' => ['type' => 'boolean']],
            'Child' => ['type' => 'object', 'properties' => ['value' => ['type' => 'integer']], 'required' => ['value'], 'additionalProperties' => false],
        ]);
        $input = $context->classes->get($context->model->sources['default']->operations[0]->body->schema)->className;
        $child = __NAMESPACE__ . '\Presence\Data\ChildData';
        $value = new $input(child: new $child(value: 2), id: 1, nullable: null, additionalProperties: ['0' => false]);
        $this->assertInstanceOf(Optional::class, $value->displayName);
        $this->assertFalse((new ReflectionClass($input))->getProperty('id')->isReadOnly());
        $this->assertSame('{"child":{"value":2},"id":1,"nullable":null,"0":false}', json_encode($codec::serialize($value), JSON_THROW_ON_ERROR));
        $this->assertStringContainsString("\$this->child->toWire(\$pointer . '/child')", $this->files->get((new ReflectionClass($input))->getFileName()));

        $decoded = $codec::hydrate(json_decode('{"id":1.0,"nullable":null,"child":{"value":2,"ignored":1},"0":false}'));
        $this->assertSame(1, $decoded->id);
        $this->assertNull($decoded->displayName);
        $this->assertSame([0 => false], $decoded->additionalProperties);
        $this->assertInstanceOf($child, $decoded->child);
        $this->assertTrue((new ReflectionClass($decoded))->getProperty('id')->isReadOnly());
        $this->assertStringContainsString("ChildData::fromWire(get_object_vars(Wire::object(\$data['child'], \$pointer . '/child')), \$pointer . '/child')", $this->files->get((new ReflectionClass($decoded))->getFileName()));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/child/value');
        $codec::hydrate(json_decode('{"id":1,"nullable":null,"child":{}}'));
    }

    public function testOptionalNonNullableResponseRejectsExplicitNull(): void
    {
        [$codec] = $this->generate('OptionalNull', ['Value' => [
            'type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'additionalProperties' => false,
        ]]);
        $this->assertNull($codec::hydrate((object) [])->name);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/name');
        $codec::hydrate((object) ['name' => null]);
    }

    public function testPresenceDocumentationAndEmptyFactoriesUseNormalPhpFormatting(): void
    {
        [$codec, $context] = $this->generate('PresenceDocumentation', ['Value' => [
            'type' => 'object', 'description' => 'Choose the supplied fields.',
            'properties' => ['first' => ['type' => 'string'], 'second' => ['type' => 'string']],
            'oneOf' => [['required' => ['first']], ['required' => ['second']]],
        ]]);
        $input = $context->classes->get($context->model->sources['default']->operations[0]->body->schema)->className;
        $this->assertStringContainsString("Choose the supplied fields.\n *\n * The source requires", file_get_contents((new ReflectionClass($input))->getFileName()));
        $this->assertSame('value', $codec::serialize(new $input(first: 'value'))->first);

        [$codec] = $this->generate('EmptyObject', ['Value' => ['type' => 'object', 'additionalProperties' => false]]);
        $value = $codec::hydrate((object) []);
        $this->assertStringContainsString('return new self();', file_get_contents((new ReflectionClass($value))->getFileName()));
        $this->assertSame('{}', json_encode($codec::serialize($value)));
    }

    public function testNestedMapListAndTupleWireKindsAndPointers(): void
    {
        [$codec] = $this->generate('Containers', ['Value' => [
            'type' => 'object', 'additionalProperties' => [
                'type' => 'array', 'items' => [
                    'type' => 'array', 'prefixItems' => [['type' => 'string'], ['type' => 'integer']], 'items' => false,
                ],
            ],
        ]]);
        $data = json_decode('{"0":[["hello",2.0],[]]}');
        $this->assertSame([0 => [['hello', 2], []]], $codec::hydrate($data));
        $this->assertSame('{"0":[["hello",2],[]]}', json_encode($codec::serialize([0 => [['hello', 2], []]])));
        $this->assertInstanceOf(stdClass::class, $codec::serialize([]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/a~1b~0/0/1');
        $codec::hydrate(json_decode('{"a/b~":[["hello","wrong"]]}'));
    }

    public function testNullableSingleArmCollectionsHydrateAndSerializeNestedValues(): void
    {
        [$codec] = $this->generate('NullableLists', [
            'Value' => ['oneOf' => [
                ['type' => 'array', 'items' => ['oneOf' => [
                    ['$ref' => '#/components/schemas/Item'], ['type' => 'null'],
                ]]],
                ['type' => 'null'],
            ]],
            'Item' => ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']], 'additionalProperties' => false],
        ]);

        $this->assertNull($codec::hydrate(null));
        $this->assertNull($codec::serialize(null));
        $values = $codec::hydrate([(object) ['id' => 1], null]);
        $this->assertSame(1, $values[0]->id);
        $this->assertNull($values[1]);
        $this->assertSame('[{"id":1},null]', json_encode($codec::serialize($values)));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/0/id');
        $codec::hydrate([(object) ['id' => 'wrong']]);
    }

    public function testNestedPrimitiveAlternativesHydrateAndSerializeOuterNull(): void
    {
        [$codec] = $this->generate('NullableAddresses', [
            'Value' => ['oneOf' => [
                ['type' => 'string', 'oneOf' => [
                    ['type' => 'string', 'format' => 'ipv4'],
                    ['type' => 'string', 'format' => 'ipv6'],
                ]],
                ['type' => 'null'],
            ]],
        ]);

        foreach ([null, '192.0.2.1', '2001:db8::1'] as $value) {
            $this->assertSame($value, $codec::hydrate($value));
            $this->assertSame($value, $codec::serialize($value));
        }
    }

    public function testScalarAndNullableListPropertiesRetainItemConversion(): void
    {
        [$codec, $context] = $this->generate('ScalarList', ['Value' => [
            'type' => 'object', 'required' => ['value'], 'additionalProperties' => false,
            'properties' => ['value' => ['oneOf' => [
                ['type' => 'string'],
                ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date']],
                ['type' => 'null'],
            ]]],
        ]]);
        $input = $context->classes->get($context->model->sources['default']->operations[0]->body->schema)->className;
        $code = file_get_contents((new ReflectionClass($input))->getFileName());
        $this->assertStringContainsString('list<CarbonImmutable>', $code);

        foreach ([null, 'inherit', []] as $value) {
            $this->assertSame($value, $codec::hydrate((object) ['value' => $value])->value);
            $this->assertSame($value, $codec::serialize(new $input(value: $value))->value);
        }

        $dates = $codec::hydrate((object) ['value' => ['2026-09-23']])->value;
        $this->assertInstanceOf(CarbonImmutable::class, $dates[0]);
        $this->assertSame(['2026-09-23'], $codec::serialize(new $input(value: $dates))->value);

        foreach ([
            static fn () => $codec::hydrate((object) ['value' => [false]]),
            static fn () => $codec::serialize(new $input(value: [false])),
        ] as $convert) {
            $failure = null;

            try {
                $convert();
            } catch (InvalidArgumentException|RuntimeException $exception) {
                $failure = $exception;
            }

            $this->assertNotNull($failure);
            $this->assertStringContainsString('/value/0', $failure->getMessage());
        }
    }

    public function testScalarAndNullableMapPropertiesRetainMemberConversion(): void
    {
        [$codec, $context] = $this->generate('ScalarMap', ['Value' => [
            'type' => 'object', 'required' => ['value'], 'additionalProperties' => false,
            'properties' => ['value' => ['oneOf' => [
                ['type' => 'string'],
                ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'format' => 'date']],
                ['type' => 'null'],
            ]]],
        ]]);
        $input = $context->classes->get($context->model->sources['default']->operations[0]->body->schema)->className;

        foreach ([null, 'inherit'] as $value) {
            $this->assertSame($value, $codec::hydrate((object) ['value' => $value])->value);
            $this->assertSame($value, $codec::serialize(new $input(value: $value))->value);
        }

        $this->assertSame([], $codec::hydrate((object) ['value' => new stdClass])->value);
        $this->assertSame('{"value":{}}', json_encode($codec::serialize(new $input(value: [])), JSON_THROW_ON_ERROR));
        $dates = $codec::hydrate((object) ['value' => (object) ['0' => '2026-10-24']])->value;
        $this->assertInstanceOf(CarbonImmutable::class, $dates[0]);
        $this->assertSame('{"value":{"0":"2026-10-24"}}', json_encode($codec::serialize(new $input(value: $dates)), JSON_THROW_ON_ERROR));

        foreach ([
            static fn () => $codec::hydrate((object) ['value' => (object) ['a/b' => false]]),
            static fn () => $codec::serialize(new $input(value: ['a/b' => false])),
        ] as $convert) {
            $failure = null;

            try {
                $convert();
            } catch (InvalidArgumentException|RuntimeException $exception) {
                $failure = $exception;
            }

            $this->assertNotNull($failure);
            $this->assertStringContainsString('/value/a~1b', $failure->getMessage());
        }
    }

    public function testObjectAndListAlternativesDispatchByContainerKind(): void
    {
        [$codec] = $this->generate('ObjectList', [
            'Value' => ['oneOf' => [
                ['$ref' => '#/components/schemas/Item'],
                ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Item']],
            ]],
            'Item' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id'], 'additionalProperties' => false],
        ]);
        $class = __NAMESPACE__ . '\ObjectList\Data\ItemData';
        $value = $codec::hydrate((object) ['id' => 7]);
        $this->assertInstanceOf($class, $value);
        $this->assertSame('{"id":7}', json_encode($codec::serialize($value)));
        $items = $codec::hydrate([(object) ['id' => 8]]);
        $this->assertInstanceOf($class, $items[0]);
        $this->assertSame('[{"id":8}]', json_encode($codec::serialize($items)));
    }

    public function testScalarAndTupleAlternativesRetainPositionalConversion(): void
    {
        [$codec] = $this->generate('ScalarTuple', ['Value' => ['oneOf' => [
            ['type' => 'string'],
            ['type' => 'array', 'prefixItems' => [['type' => 'string', 'format' => 'date'], ['type' => 'integer']], 'items' => false],
        ]]]);
        $value = $codec::hydrate(['2026-09-23', 7.0]);
        $this->assertInstanceOf(CarbonImmutable::class, $value[0]);
        $this->assertSame(['2026-09-23', 7], $codec::serialize($value));
        $this->assertSame('inherit', $codec::serialize($codec::hydrate('inherit')));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected tuple position at [/2]');
        $codec::hydrate(['2026-09-23', 7, 'extra']);
    }

    public function testInputBagCannotOverwriteEvenAnOmittedDeclaredProperty(): void
    {
        [$codec, $context] = $this->generate('BagCollision', ['Value' => [
            'type' => 'object', 'properties' => ['name' => ['type' => 'string']],
        ]]);
        $input = $context->classes->get($context->model->sources['default']->operations[0]->body->schema)->className;
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/name');
        $codec::serialize(new $input(additionalProperties: ['name' => 'unexpected']));
    }

    public function testNumericInputUnionKeepsEnumBackingValuesAndConvertedNumbers(): void
    {
        [$codec, $context] = $this->generate('NumericUnion', [
            'Value' => ['type' => 'object', 'properties' => ['value' => [
                'writeOnly' => true,
                'anyOf' => [['$ref' => '#/components/schemas/Choice'], ['type' => 'number']],
            ]], 'required' => ['value'], 'additionalProperties' => false],
            'Choice' => ['type' => 'integer', 'enum' => [1, 2]],
        ]);
        $input = $context->classes->get($context->model->sources['default']->operations[0]->body->schema)->className;
        $choice = __NAMESPACE__ . '\NumericUnion\Enums\Choice';

        $this->assertSame(1, $codec::serialize(new $input(value: $choice::from(1)))->value);
        $this->assertSame(1.5, $codec::serialize(new $input(value: 1.5))->value);
    }

    public function testDiscriminatorUsesNumericTagsWithoutChangingTheirWireType(): void
    {
        [$codec, $context] = $this->generate('NumericTags', $this->cases(['type' => 'integer']));
        $value = $codec::hydrate((object) ['kind' => 1, 'first' => 'yes']);
        $this->assertSame(1, $value->kind);
        $this->assertSame('yes', $value->first);
        $input = __NAMESPACE__ . '\NumericTags\Data\FirstInput';
        $wire = $codec::serialize(new $input(kind: 1, first: 'yes'));
        $this->assertSame(1, $wire->kind);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/kind');
        $codec::serialize(new $input(kind: 2, first: 'wrong case'));
    }

    public function testDiscriminatorPresenceIsNotCheckedAgainForAnOptionalProperty(): void
    {
        $schemas = $this->cases(['type' => 'string']);
        unset($schemas['Value']['required']);
        [$codec] = $this->generate('OptionalTag', $schemas);
        $value = $codec::hydrate((object) ['kind' => '1', 'first' => 'value']);
        $class = $value::class;

        $this->assertSame('1', $value->kind);
        $this->assertSame('value', $value->first);
        $this->assertSame(1, substr_count(file_get_contents((new ReflectionClass($class))->getFileName()), "array_key_exists('kind', \$data)"));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/kind');
        $class::fromWire(['first' => 'value'], '');
    }

    #[DataProvider('enumTags')]
    public function testOwnEnumTagsKeepWireValuesAndRejectOtherCases(string $type, array $members, bool $narrow): void
    {
        $schemas = $this->cases(['type' => $type, 'enum' => $members]);

        if ($narrow) {
            $schemas['First']['properties']['kind'] = ['enum' => [$members[0]]];
            $schemas['Second']['properties']['kind'] = ['enum' => [$members[1]]];
        }

        $namespace = 'EnumTags' . ucfirst($type) . ($narrow ? 'Narrow' : 'Broad');
        [$codec] = $this->generate($namespace, $schemas);
        $input = __NAMESPACE__ . '\\' . $namespace . '\Data\FirstInput';
        $enum = (new ReflectionClass($input))->getProperty('kind')->getType()->getName();
        $value = new $input(kind: $enum::from($members[0]), first: 'value');
        $this->assertSame($members[0], $value->toWire()->kind);
        $this->assertSame($members[0], $codec::serialize($value)->kind);

        if (! $narrow) {
            $value->kind = $enum::from($members[1]);
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('/kind');
            $value->toWire();
        }
    }

    /**
     * Cover complete and partial enum guarantees for each backing type.
     */
    public static function enumTags(): iterable
    {
        yield 'string complete' => ['string', ['1', '2'], true];
        yield 'integer complete' => ['integer', [1, 2], true];
        yield 'string partial' => ['string', ['1', '2'], false];
        yield 'integer partial' => ['integer', [1, 2], false];
    }

    public function testOwnIntegerEnumProofUsesItsEmittedBackingValue(): void
    {
        $schemas = $this->cases(['type' => 'integer']);
        $schemas['Value']['discriminator']['mapping'] = (object) ['1000000000000000' => 'First', '2' => 'Second'];
        $schemas['First']['properties']['kind'] = ['enum' => [1e15]];
        $schemas['Second']['properties']['kind'] = ['enum' => [2]];
        [$codec] = $this->generate('ExponentEnumTag', $schemas);
        $input = __NAMESPACE__ . '\ExponentEnumTag\Data\FirstInput';
        $reflection = new ReflectionClass($input);
        $enum = $reflection->getProperty('kind')->getType()->getName();
        $value = new $input(kind: $enum::from(1000000000000000), first: 'value');

        $this->assertSame(1000000000000000, $codec::serialize($value)->kind);
        $this->assertStringNotContainsString('Invalid discriminator tag', file_get_contents($reflection->getFileName()));
    }

    #[DataProvider('singletonTagKinds')]
    public function testRequiredSingletonTagsDefaultWithoutChangingOptionalValues(bool $backed): void
    {
        $schemas = $this->cases($backed ? ['enum' => ['1', '2']] : ['type' => 'string']);
        $schemas['First']['properties']['kind'] = ['const' => '1'];
        $schemas['First']['properties']['optional'] = ['const' => 'fixed'];
        $schemas['First']['properties']['clear'] = ['type' => 'null'];
        $schemas['First']['properties']['defaulted'] = ['type' => 'string', 'default' => 'annotation'];
        $schemas['First']['required'] = ['first'];
        $name = $backed ? 'DefaultEnumTag' : 'DefaultScalarTag';
        [$codec] = $this->generate($name, $schemas);
        $input = __NAMESPACE__ . '\\' . $name . '\Data\FirstInput';
        $reflection = new ReflectionClass($input);
        $constructor = $reflection->getConstructor();
        $this->assertSame('first', $constructor->getParameters()[0]->getName());
        $this->assertSame(1, $constructor->getNumberOfRequiredParameters());

        $value = new $input(first: 'value');
        $wire = $codec::serialize($value);
        $this->assertSame('1', $wire->kind);
        $this->assertFalse(property_exists($wire, 'optional'));
        $this->assertFalse(property_exists($wire, 'clear'));
        $this->assertFalse(property_exists($wire, 'defaulted'));
        $this->assertNull($codec::serialize(new $input(first: 'value', clear: null))->clear);

        if ($backed) {
            $this->assertSame('1', $value->kind->value);
            $this->assertCount(1, $value->kind::cases());
        } else {
            $value->kind = '2';
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('/kind');
            $value->toWire();
        }
    }

    /**
     * Cover defaults for existing backed enums and scalar-only constants.
     */
    public static function singletonTagKinds(): iterable
    {
        yield 'backed' => [true];
        yield 'scalar' => [false];
    }

    #[DataProvider('singletonTagKinds')]
    public function testMappedCaseDefaultsSelectOneValueWithoutNarrowingThePropertyEnum(bool $backed): void
    {
        $name = $backed ? 'MappedEnumDefault' : 'MappedStringDefault';
        $schemas = $this->cases($backed ? ['enum' => ['1', '2']] : ['type' => 'string']);

        if (! $backed) {
            unset($schemas['Value']['discriminator']['mapping']);
        }

        [$codec] = $this->generate($name, $schemas);
        $input = __NAMESPACE__ . '\\' . $name . '\Data\FirstInput';
        $value = new $input(first: 'value');

        $this->assertSame($backed ? '1' : 'First', $codec::serialize($value)->kind);

        if ($backed) {
            $this->assertCount(2, $value->kind::cases());
            $value->kind = $value->kind::from('2');
        } else {
            $value->kind = '2';
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/kind');
        $value->toWire();
    }

    public function testAmbiguousTagCarriersKeepTheirRequiredConstructorArgument(): void
    {
        [$codec] = $this->generate('AmbiguousTagDefault', $this->cases(['type' => ['string', 'integer']]));
        $input = __NAMESPACE__ . '\AmbiguousTagDefault\Data\FirstInput';
        $parameter = (new ReflectionClass($input))->getConstructor()->getParameters()[0];

        $this->assertSame('kind', $parameter->getName());
        $this->assertFalse($parameter->isDefaultValueAvailable());
        $this->assertSame(1, $codec::serialize(new $input(kind: 1))->kind);
        $this->assertSame('1', $codec::serialize(new $input(kind: '1'))->kind);
    }

    public function testRepeatedTagRequirementsShareChecksButDifferentSetsStillConstrainBothDirections(): void
    {
        foreach ([false, true] as $different) {
            $assignment = '#/components/schemas/Base/$defs/Assignment';
            $mapping = ['assign' => $assignment, 'unassign' => $assignment];
            $baseMapping = $different ? [...$mapping, 'alias' => $assignment] : $mapping;
            [$codec] = $this->generate($different ? 'DistinctTagSets' : 'RepeatedTagSets', [
                'Value' => ['anyOf' => [['$ref' => $assignment]],
                    'discriminator' => ['propertyName' => 'kind', 'mapping' => $mapping]],
                'Base' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']],
                    'required' => ['kind'], 'discriminator' => ['propertyName' => 'kind', 'mapping' => $baseMapping],
                    '$defs' => [
                        'Assignment' => ['allOf' => [['$ref' => '#/components/schemas/Base']],
                            'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
                    ]],
            ]);
            $wire = (object) ['kind' => 'assign', 'id' => 7];
            $value = $codec::hydrate($wire);
            $this->assertEquals($wire, $codec::serialize($value));
            $class = $value::class;
            $code = file_get_contents((new ReflectionClass($class))->getFileName());
            $this->assertSame($different ? 4 : 2, substr_count($code, 'Unexpected discriminator tag'));

            foreach ([
                static fn () => $class::fromWire(['kind' => 'alias', 'id' => 7], ''),
                static fn () => (new $class(kind: 'alias', id: 7))->toWire(),
            ] as $convert) {
                $failure = null;

                try {
                    $convert();
                } catch (InvalidArgumentException|RuntimeException $exception) {
                    $failure = $exception;
                }

                $this->assertNotNull($failure);
                $this->assertStringContainsString('/kind', $failure->getMessage());
            }
        }
    }

    public function testReadOnlyInputTagIsOmittedWithoutLosingCaseSerialization(): void
    {
        [$codec] = $this->generate('ReadOnlyTag', $this->cases(['type' => 'string', 'readOnly' => true]));
        $input = __NAMESPACE__ . '\ReadOnlyTag\Data\FirstInput';
        $this->assertSame('{"first":"yes"}', json_encode($codec::serialize(new $input(first: 'yes'))));
        $this->assertSame('1', $codec::hydrate((object) ['kind' => '1', 'first' => 'yes'])->kind);
    }

    public function testNullableDiscriminatedValuesHandleNullBeforeCaseSelection(): void
    {
        $schemas = $this->cases(['type' => 'integer']);

        foreach ($schemas as &$schema) {
            $schema['type'] = ['object', 'null'];
        }

        unset($schema);
        [$codec] = $this->generate('NullableCases', $schemas);
        $this->assertNull($codec::serialize(null));
        $this->assertNull($codec::hydrate(null));
        $input = __NAMESPACE__ . '\NullableCases\Data\FirstInput';
        $value = $codec::hydrate($codec::serialize(new $input(kind: 1, first: 'yes')));
        $this->assertSame(1, $value->kind);
        $this->assertSame('yes', $value->first);
        $this->expectException(InvalidArgumentException::class);
        $codec::serialize('not a case');
    }

    #[DataProvider('legacyNullableObjects')]
    public function testLegacyNullOnlyAlternativeKeepsItsTypedObjectFactory(string $kind, bool $nullableMember, int $nulls, bool $nullable): void
    {
        $name = 'NullableObject' . $kind . (int) $nullableMember . $nulls;
        [$codec, $context] = $this->generate($name, [
            'Value' => [$kind => [
                ['$ref' => '#/components/schemas/Droplet'],
                ...array_fill(0, $nulls, ['type' => 'string', 'nullable' => true, 'enum' => [null]]),
            ]],
            'Droplet' => ['type' => 'object', 'nullable' => $nullableMember, 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id'], 'additionalProperties' => false],
        ], version: '3.0.3');
        $operation = $context->model->sources['default']->operations[0];
        $type = $context->types->resolve($operation->body->schema)->native;
        $class = __NAMESPACE__ . '\\' . $name . '\Data\ValueData';

        $this->assertSame($class . ($nullable ? '|null' : ''), $type);

        foreach (['hydrate', 'serialize'] as $method) {
            if ($nullable) {
                $this->assertNull($codec::$method(null));
                continue;
            }

            try {
                $codec::$method(null);
            } catch (RuntimeException|InvalidArgumentException $exception) {
                $this->assertSame($method === 'hydrate' ? 'Expected object at [].' : 'Unexpected value type at [].', $exception->getMessage());
                continue;
            }

            $this->fail('A oneOf value matched more than one null arm.');
        }

        $value = $codec::hydrate((object) ['id' => 42]);
        $this->assertInstanceOf($class, $value);
        $this->assertSame(42, $value->id);
        $this->assertSame('{"id":42}', json_encode($codec::serialize($value)));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/id');
        $codec::hydrate((object) []);
    }

    /**
     * Keep enum-expressed null multiplicity consistent with native null schemas.
     */
    public static function legacyNullableObjects(): iterable
    {
        yield 'one null' => ['oneOf', false, 1, true];
        yield 'repeated null' => ['oneOf', false, 2, false];
        yield 'nullable member' => ['oneOf', true, 1, false];
        yield 'anyOf repeats' => ['anyOf', true, 2, true];
    }

    public function testEnclosingDiscriminatorChecksAnOverriddenSubclassSerializer(): void
    {
        [$codec] = $this->generate('SubclassTag', $this->cases(['type' => 'integer']));
        $value = new class(kind: 1) extends SubclassCase {
            /**
             * Return another case's tag from a caller-defined serializer.
             */
            public function toWire(string $pointer = ''): stdClass
            {
                return (object) ['kind' => 2];
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/kind');
        $codec::serialize($value);
    }

    public function testMapOnlyCaseValidatesItsTagInBothDirections(): void
    {
        [$codec] = $this->generate('TaggedMap', [
            'Value' => ['oneOf' => [['$ref' => '#/components/schemas/Case']], 'discriminator' => ['propertyName' => 'kind']],
            'Case' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
        ]);

        $valid = ['kind' => 'Case', 'value' => 'present'];
        $this->assertSame($valid, $codec::hydrate((object) $valid));
        $this->assertEquals((object) $valid, $codec::serialize($valid));

        foreach (['hydrate' => (object) ['kind' => 'other'], 'serialize' => ['kind' => 'other']] as $method => $value) {
            try {
                $codec::$method($value);
                $this->fail("Expected {$method} to reject the discriminator.");
            } catch (InvalidArgumentException|RuntimeException $exception) {
                $this->assertStringContainsString('/kind', $exception->getMessage());
            }
        }
    }

    public function testNullableMappedCaseUsesTheEnclosingObjectContract(): void
    {
        [$codec] = $this->generate('MixedCase', [
            'Value' => ['type' => ['object', 'null'], 'oneOf' => [['$ref' => '#/components/schemas/Case']], 'discriminator' => ['propertyName' => 'kind']],
            'Case' => ['type' => ['object', 'null']],
        ], static fn (TypeMapping $types) => $types->schema('Case', 'mixed'));

        $this->assertNull($codec::serialize(null));
        $this->assertNull($codec::hydrate(null));
        $object = (object) ['kind' => 'Case'];
        $this->assertEquals($object, $codec::serialize(['kind' => 'Case']));
        $this->assertSame(['kind' => 'Case'], $codec::hydrate($object));
        $this->expectException(InvalidArgumentException::class);
        $codec::serialize('Case');
    }

    public function testOverlappingExternalCaseTypesDoNotSelectTheFirstSerializer(): void
    {
        [$codec] = $this->generate('OverlappingCases', [
            'Value' => ['type' => 'object', 'oneOf' => [['$ref' => '#/components/schemas/First'], ['$ref' => '#/components/schemas/Second']], 'discriminator' => ['propertyName' => 'kind']],
            'First' => ['type' => 'object'],
            'Second' => ['type' => 'object'],
        ], static function (TypeMapping $types): void {
            $mapping = ExternalType::make(DataGeneratorCaseContract::class)->providedBy('test/adapters')
                ->hydrateUsing(DataGeneratorCase::class, 'fromWire')->serializeUsing('toWire');
            $types->schema('First', $mapping)->schema('Second', $mapping);
        }, ['test/adapters' => '*']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Ambiguous or incompatible discriminator case');
        $codec::serialize(new DataGeneratorCase((object) ['kind' => 'First']));
    }

    public function testWriteOnlyResponseTagIsReadBeforePruning(): void
    {
        [$codec] = $this->generate('WriteOnlyTag', $this->cases(['type' => 'string', 'writeOnly' => true]));
        $value = $codec::hydrate((object) ['kind' => '1', 'first' => 'yes']);
        $this->assertSame('yes', $value->first);
        $this->assertFalse(property_exists($value, 'kind'));
        $this->assertSame([], $value->additionalProperties);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/kind');
        $codec::hydrate((object) ['first' => 'yes']);
    }

    public function testInheritedDiscriminatorsDelegateToConcreteDescendants(): void
    {
        [$codec] = $this->generate('Hierarchy', [
            'Value' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']], 'required' => ['kind'], 'discriminator' => ['propertyName' => 'kind']],
            'Child' => ['allOf' => [['$ref' => '#/components/schemas/Value']], 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
            'Grandchild' => ['allOf' => [['$ref' => '#/components/schemas/Child']], 'properties' => ['count' => ['type' => 'integer']], 'required' => ['count']],
        ]);
        $root = $codec::hydrate((object) ['kind' => 'Value']);
        $child = $codec::hydrate((object) ['kind' => 'Child', 'name' => 'small']);
        $grandchild = $codec::hydrate((object) ['kind' => 'Grandchild', 'name' => 'smallest', 'count' => 3]);
        $this->assertSame(__NAMESPACE__ . '\Hierarchy\Data\ValueData', $root::class);
        $this->assertSame(__NAMESPACE__ . '\Hierarchy\Data\ChildData', $child::class);
        $this->assertSame(__NAMESPACE__ . '\Hierarchy\Data\GrandchildData', $grandchild::class);
        $this->assertEquals((object) ['count' => 3, 'kind' => 'Grandchild', 'name' => 'smallest'], $codec::serialize($grandchild));
    }

    public function testRecursiveDtoFactoriesStopAtClassBoundaries(): void
    {
        [$codec] = $this->generate('Recursive', ['Value' => [
            'type' => ['object', 'null'], 'properties' => ['next' => ['$ref' => '#/components/schemas/Value']],
        ]]);
        $value = $codec::hydrate(json_decode('{"next":{"next":null}}'));
        $this->assertSame($value::class, $value->next::class);
        $this->assertNull($value->next->next);
    }

    public function testListItemsRejectOptionalAndTupleTailReportsItsFirstForbiddenPosition(): void
    {
        [$codec] = $this->generate('TupleLimit', ['Value' => [
            'type' => 'array', 'prefixItems' => [['type' => 'string']], 'items' => false,
        ]]);

        foreach ([[new Optional], ['first', 'second']] as $value) {
            try {
                $codec::serialize($value);
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($value[0] instanceof Optional ? '/0' : '/1', $exception->getMessage());

                continue;
            }

            $this->fail('An invalid tuple item was serialized.');
        }
    }

    public function testExternalCasesRetainEnclosingTagsAndAcceptInterfaceImplementations(): void
    {
        [$codec] = $this->generate('ExternalCase', [
            'Value' => ['type' => 'object', 'oneOf' => [['$ref' => '#/components/schemas/Case']], 'discriminator' => ['propertyName' => 'kind']],
            'Case' => ['type' => 'object'],
        ], static fn (TypeMapping $types) => $types->schema('Case', ExternalType::make(DataGeneratorCaseContract::class)
            ->providedBy('test/adapters')->hydrateUsing(DataGeneratorCase::class, 'fromWire')->serializeUsing('toWire')), ['test/adapters' => '*']);

        $value = $codec::hydrate((object) ['kind' => 'Case', 'nested' => (object) ['unchanged' => true]]);
        $this->assertInstanceOf(DataGeneratorCase::class, $value);
        $this->assertSame($value->payload, $codec::serialize($value));

        foreach (['wrong', null, INF, []] as $tag) {
            try {
                $codec::serialize(new DataGeneratorCase((object) ['kind' => $tag]));
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('/kind', $exception->getMessage());

                continue;
            }

            $this->fail('An external case bypassed its enclosing tag check.');
        }
    }

    public function testUnconstrainedListItemsKeepJsonKindsButRejectOptionalAndNonFiniteValues(): void
    {
        [$codec] = $this->generate('UnknownItems', ['Value' => ['type' => 'array']]);
        $object = (object) ['0' => false];
        $this->assertSame([null, false, $object, []], $codec::serialize([null, false, $object, []]));
        $this->assertSame('[{"name":"value"}]', json_encode($codec::serialize([['name' => 'value']])));

        foreach ([new Optional, INF] as $invalid) {
            try {
                $codec::serialize([$invalid]);
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('/0', $exception->getMessage());

                continue;
            }

            $this->fail('An unconstrained list item accepted a non-JSON value.');
        }
    }

    public function testResponseAttachmentCustomizerDoesNotBecomeAProviderField(): void
    {
        [$codec] = $this->generate('ResponseAttachment', ['Value' => [
            'type' => 'object', 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id'], 'additionalProperties' => false,
        ]], customizers: [static function (GeneratedType $artifact): void {
            if ($artifact->kind() === ArtifactKind::Data) {
                $artifact->namespace()->addUse(WithResponse::class)->addUse(HasResponse::class);
                $artifact->type()->addImplement(WithResponse::class)->addTrait(HasResponse::class);
            }
        }]);
        $value = $codec::hydrate((object) ['id' => 1]);
        $response = Double::for(Response::class)->strict();

        $this->assertInstanceOf(WithResponse::class, $value);
        $this->assertSame($response, $value->setResponse($response)->getResponse());
        $this->assertSame('{"id":1}', json_encode($codec::serialize($value)));
    }

    public function testConfiguredDateFormatsApplyToTypedPropertiesAndCollectionItems(): void
    {
        [$codec, $context] = $this->generate('DateFormats', ['Value' => [
            'type' => 'object', 'properties' => [
                'date' => ['type' => 'string', 'format' => 'date'],
                'times' => ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'date-time']],
            ], 'required' => ['date', 'times'], 'additionalProperties' => false,
        ]], static fn (TypeMapping $types) => $types->dateFormat("Y/m/d'")->dateTimeFormat('Y-m-d\TH:i:sP'));
        $input = $context->classes->get($context->model->sources['default']->operations[0]->body->schema)->className;
        $date = new CarbonImmutable('2026-09-20T05:30:00.123456Z');
        $value = $codec::serialize(new $input(date: $date, times: [$date]));

        $this->assertSame("2026/09/20'", $value->date);
        $this->assertSame(['2026-09-20T05:30:00+00:00'], $value->times);
        $this->assertSame('2026-09-20', $codec::hydrate((object) ['date' => '2026-09-20', 'times' => []])->date->format('Y-m-d'));
    }

    /**
     * Describe two explicit cases with a configurable tag property.
     */
    private function cases(array $tag): array
    {
        return [
            'Value' => [
                'type' => 'object', 'properties' => ['kind' => $tag], 'required' => ['kind'],
                'oneOf' => [['$ref' => '#/components/schemas/First'], ['$ref' => '#/components/schemas/Second']],
                'discriminator' => ['propertyName' => 'kind', 'mapping' => (object) ['1' => 'First', '2' => 'Second']],
            ],
            'First' => ['type' => 'object', 'properties' => ['first' => ['type' => 'string']]],
            'Second' => ['type' => 'object', 'properties' => ['second' => ['type' => 'string']]],
        ];
    }

    /**
     * Load generated models and root conversion methods without booting an application.
     */
    private function generate(string $name, array $schemas, ?Closure $configure = null, array $requirements = [], array $customizers = [], string $version = '3.1.0'): array
    {
        $namespace = __NAMESPACE__ . '\\' . $name;
        $layout = $this->packageLayout($namespace, $requirements);
        $content = ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Value']]];
        $this->writeDocument('api.json', [
            'openapi' => $version, 'info' => ['title' => 'Values', 'version' => '1'],
            'paths' => ['/value' => ['post' => [
                'operationId' => 'value', 'requestBody' => ['content' => $content],
                'responses' => ['200' => ['description' => 'Value', 'content' => $content]],
            ]]], 'components' => ['schemas' => $schemas],
        ]);
        $builder = SdkDefinition::make('api.json', $namespace);

        if ($configure !== null) {
            $builder->types($configure);
        }

        foreach ($customizers as $customizer) {
            $builder->customizeClasses($customizer);
        }

        $definition = $builder->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $generator = new DataGenerator($context);
        $artifacts = [];

        foreach ($classes->all() as $schema) {
            $artifacts[] = $schema->kind === ArtifactKind::Data ? $generator->generate($schema)
                : (new EnumGenerator($names))->generate($schema->className, $schema->path, $schema->node->enum, $schema->primary);
        }

        $scope = new PhpNamespace($namespace);
        $class = $scope->addClass('Codec');
        $values = new ValueRenderer($context, $scope, $class);
        $operation = $model->sources['default']->operations[0];

        foreach (['hydrate' => $operation->responses->branches[0]->value->path->schema, 'serialize' => $operation->body->schema] as $method => $use) {
            $function = $class->addMethod($method)->setPublic()->setStatic()->setReturnType($method === 'hydrate' ? $context->types->resolve($use)->native : 'mixed');
            $function->addParameter('value')->setType('mixed');
            $function->setBody('return ' . $values->{$method}($use, '$value', "''") . ';');
        }

        $source = $operation->source->rawSource->node;
        $artifacts[] = new GeneratedType(ArtifactKind::Support, $namespace . '\Codec', 'Codec.php', $scope, $class, $source);
        $wire = new WireGenerator;
        $support = $wire->generate($namespace, $source, ...array_unique([...$generator->helpers(), ...$values->helpers()]));

        if ($support === []) {
            $support[] = $wire->exception($namespace, $source);
        }

        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        foreach ([...$support, ...$artifacts] as $artifact) {
            $path = $this->tempDir . '/generated/' . $artifact->path();
            $this->files->ensureDirectoryExists(dirname($path));
            $this->files->put($path, $renderer->render($artifact, $definition->customizers));
            require $path;
        }

        return [$namespace . '\Codec', $context];
    }
}

interface DataGeneratorCaseContract
{
    /**
     * Return the adapter-owned wire object.
     */
    public function toWire(): stdClass;
}

class DataGeneratorCase implements DataGeneratorCaseContract
{
    /**
     * Retain an adapter-owned object without inspecting its nested values.
     */
    public function __construct(public stdClass $payload)
    {
    }

    /**
     * Construct an external case from an object-valued wire payload.
     */
    public static function fromWire(stdClass $value): self
    {
        return new self($value);
    }

    /**
     * Return the original object for the enclosing discriminator check.
     */
    public function toWire(): stdClass
    {
        return $this->payload;
    }
}
