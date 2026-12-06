<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Rendering;

use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\ExternalMethod;
use Hypervel\SdkGenerator\Definition\ExternalTypeMapping;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\Artifacts\WireGenerator;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\PhpType;
use Hypervel\SdkGenerator\Generation\ScalarConversion;
use Hypervel\SdkGenerator\Generation\ScalarConversionKind;
use Hypervel\SdkGenerator\OpenApi\Model\EnumShape;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaComposition;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaDirection;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\SdkGenerator\Rendering\ScalarRenderer;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\SdkGenerator\TestCase;
use InvalidArgumentException;
use Nette\PhpGenerator\PhpNamespace;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;

use function dirname;
use function hash;
use function is_array;

class ScalarRendererTest extends TestCase
{
    #[DataProvider('nativeValues')]
    public function testNativeConversionsEnforceKindsAndRetainNull(array $kinds, string $type, mixed $value, mixed $expected, mixed $invalid): void
    {
        [$class] = $this->load($this->conversion(ScalarConversionKind::Native, $kinds, new PhpType($type)));

        $this->assertSame($expected, $class::hydrate($value, '/a~1b'));
        $this->assertSame($expected, $class::serialize($value, '/a~1b'));

        try {
            $class::hydrate($invalid, '/a~1b');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('/a~1b', $error->getMessage());
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('/a~1b');
            $class::serialize($invalid, '/a~1b');

            return;
        }

        $this->fail('Invalid native value was hydrated.');
    }

    /**
     * Cover precision, scalar unions and falsy values through emitted PHP.
     */
    public static function nativeValues(): iterable
    {
        yield 'integer' => [['integer'], 'int', 1.0, 1, 1.5];
        yield 'integer range' => [['integer'], 'int', PHP_INT_MAX, PHP_INT_MAX, (float) PHP_INT_MAX];
        yield 'number' => [['number'], 'float', 1, 1.0, INF];
        yield 'nullable' => [['null', 'string'], 'null|string', null, null, false];
        yield 'boolean' => [['boolean', 'string'], 'bool|string', false, false, 0];
    }

    public function testDateRoundTripUsesTheDeclaredFormat(): void
    {
        [$class] = $this->load($this->conversion(ScalarConversionKind::Date, ['string'], new PhpType(CarbonImmutable::class), format: 'date-time'));
        $date = $class::hydrate('2026-09-20T10:00:00.123456+05:30', '/created');

        $this->assertInstanceOf(CarbonImmutable::class, $date);
        $this->assertSame('2026-09-20T10:00:00.123456+05:30', $class::serialize($date, '/created'));
        $this->expectException(InvalidArgumentException::class);
        $class::serialize('2026-09-20', '/created');
    }

    #[DataProvider('enumModes')]
    public function testEnumModesUseBackedCasesAndKeepOpenUnknownValues(EnumMode $mode): void
    {
        $type = $mode === EnumMode::Open ? new PhpType('string|' . ScalarRendererStatus::class) : new PhpType(ScalarRendererStatus::class);
        [$class] = $this->load($this->conversion(ScalarConversionKind::Enum, ['string'], $type, enum: new EnumShape($mode, 'string', ['string'], [])));

        $this->assertSame(ScalarRendererStatus::Ready, $class::hydrate('ready', '/status'));
        $this->assertSame('ready', $class::serialize(ScalarRendererStatus::Ready, '/status'));

        if ($mode === EnumMode::Open) {
            $this->assertSame('new', $class::hydrate('new', '/status'));
            $this->assertSame('new', $class::serialize('new', '/status'));

            return;
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown enum value at [/status]');
        $class::hydrate('new', '/status');
    }

    /**
     * Exercise each backed enum conversion contract.
     */
    public static function enumModes(): iterable
    {
        yield [EnumMode::Native];
        yield [EnumMode::Open];
    }

    #[DataProvider('objectFactories')]
    public function testObjectAdaptersRetainNestedKindsAndUseTheDeclaredParameter(string $factory, string $serializer): void
    {
        $mapping = $this->mapping($factory, $serializer);
        [$class, $code] = $this->load($this->conversion(ScalarConversionKind::External, ['object'], new PhpType(ScalarRendererValue::class), external: $mapping));
        $wire = (object) ['items' => [], 'empty' => new stdClass, '0' => 'zero'];
        $value = $class::hydrate($wire, '/value');

        $this->assertSame($wire->empty, is_array($value->value) ? $value->value['empty'] : $value->value->empty);
        $result = $class::serialize($value, '/value');
        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertSame([], $result->items);
        $this->assertSame($wire->empty, $result->empty);
        $this->assertSame('zero', $result->{'0'});
        $this->assertStringNotContainsString('if (! $result instanceof', $code);

        if ($factory === 'fromObject') {
            $this->assertSame($wire, $value->value);
            $this->assertSame($wire, $result);
            $this->assertStringNotContainsString('get_object_vars', $code);
        }
    }

    /**
     * Distinguish object-taking factories from array-taking factories.
     */
    public static function objectFactories(): iterable
    {
        yield ['fromObject', 'toObject'];
        yield ['fromObject', 'toObjectOrArray'];
        yield ['fromArray', 'toValue'];
    }

    public function testOpaqueAdaptersKeepListsDistinctFromObjectsAndValidateResults(): void
    {
        [$class] = $this->load($this->conversion(ScalarConversionKind::External, null, new PhpType(ScalarRendererValue::class), external: $this->mapping('fromArray', 'toValue')));

        $value = $class::hydrate([], '/value');
        $this->assertSame([], $class::serialize($value, '/value'));

        try {
            $class::hydrate(new stdClass, '/value');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('/value', $error->getMessage());
            $this->expectException(InvalidArgumentException::class);
            $class::serialize(new ScalarRendererValue(new ScalarRendererValue(null)), '/value');

            return;
        }

        $this->fail('An opaque array factory accepted an object.');
    }

    public function testUntypedFactoryResultIsCheckedBeforeReturning(): void
    {
        [$class, $code] = $this->load($this->conversion(ScalarConversionKind::External, ['string'], new PhpType(ScalarRendererValue::class), external: $this->mapping('wrongResult', 'toValue')));

        $this->assertStringContainsString('if (! $result instanceof', $code);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Factory returned an incompatible object at [/value]');
        $class::hydrate('value', '/value');
    }

    public function testOpaqueArrayFactoriesRequireListsWithoutReinterpretingMaps(): void
    {
        [$class] = $this->load($this->conversion(ScalarConversionKind::External, null, new PhpType(ScalarRendererValue::class), external: $this->mapping('fromArray', 'toValue')));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('/value');
        $class::hydrate(['key' => 'value'], '/value');
    }

    public function testFactoryThatCannotReceiveDecodedValuesFailsDuringGeneration(): void
    {
        $conversion = $this->conversion(ScalarConversionKind::External, null, new PhpType(ScalarRendererValue::class), external: $this->mapping('fromDomainObject', 'toValue'));
        $renderer = new ScalarRenderer(new PhpNamespace('Example'), 'Example', (new TypeMapping)->freeze($this->packageLayout(), []));

        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('accepts no decoded value');
        $renderer->hydrate($conversion);
    }

    public function testTypedStaticAdaptersNormalizeNumbersAndOmitProvedChecks(): void
    {
        $mapping = new ExternalTypeMapping(
            ScalarRendererValue::class,
            ExternalMethod::resolve(ScalarRendererValue::class, 'fromInteger', true, 1, '/sdk.php'),
            ExternalMethod::resolve(ScalarRendererValue::class, 'toInteger', true, 1, '/sdk.php'),
            true,
            [],
        );
        [$class, $code] = $this->load($this->conversion(ScalarConversionKind::External, ['integer'], new PhpType(ScalarRendererValue::class), external: $mapping));

        $value = $class::hydrate(1.0, '/id');
        $this->assertSame(1, $value->value);
        $this->assertSame(1, $class::serialize($value, '/id'));
        $this->assertStringNotContainsString('is_int', $code);
        $this->assertStringNotContainsString('if (! $result instanceof', $code);
    }

    public function testKnownObjectAndListUnionUsesArrayAdaptersWithoutRewritingOpaqueValues(): void
    {
        [$class] = $this->load($this->conversion(ScalarConversionKind::External, ['array', 'object'], new PhpType(ScalarRendererValue::class), external: $this->mapping('fromArray', 'toValue')));
        $object = (object) ['nested' => new stdClass];
        $value = $class::hydrate($object, '/value');
        $this->assertSame(['nested' => $object->nested], $value->value);
        $result = $class::serialize($value, '/value');
        $this->assertInstanceOf(stdClass::class, $result);
        $this->assertSame($object->nested, $result->nested);
        $this->assertSame([], $class::serialize($class::hydrate([], '/value'), '/value'));

        $emptyObject = new stdClass;
        $this->assertSame($emptyObject, $class::serialize(new ScalarRendererValue($emptyObject), '/value'));
    }

    public function testNumericUnionSerializerKeepsListsAndConvertsObjectMaps(): void
    {
        [$class] = $this->load($this->conversion(ScalarConversionKind::External, ['array', 'number', 'object'], new PhpType(ScalarRendererValue::class), external: $this->mapping('fromArray', 'toNumberOrArray')));

        $this->assertSame([1], $class::serialize(new ScalarRendererValue([1]), '/value'));
        $this->assertEquals((object) ['count' => 1], $class::serialize(new ScalarRendererValue(['count' => 1]), '/value'));
        $this->assertSame(1.0, $class::serialize(new ScalarRendererValue(1), '/value'));
    }

    #[DataProvider('numericResults')]
    public function testNativeFloatReturnsStillNeedFiniteAndIntegerPrecisionChecks(array $kinds, float $value, int|float $expected, float $invalid): void
    {
        [$class, $code] = $this->load($this->conversion(ScalarConversionKind::External, $kinds, new PhpType(ScalarRendererValue::class), external: $this->mapping('fromFloat', 'toFloat')));

        $this->assertSame($expected, $class::serialize(new ScalarRendererValue($value), '/value'));
        $this->assertStringNotContainsString('is_float', $code);
        $this->assertStringNotContainsString('is_int', $code);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/value');
        $class::serialize(new ScalarRendererValue($invalid), '/value');
    }

    /**
     * Validate numeric facts not established by a native float declaration.
     */
    public static function numericResults(): iterable
    {
        yield 'number' => [['number'], -0.0, -0.0, INF];
        yield 'integer fraction' => [['integer'], 1.0, 1, 1.5];
        yield 'integer precision' => [['integer'], 1.0, 1, 9_007_199_254_740_992.0];
    }

    public function testNativeArrayReturnDoesNotProveAList(): void
    {
        [$class, $code] = $this->load($this->conversion(ScalarConversionKind::External, ['array'], new PhpType(ScalarRendererValue::class), external: $this->mapping('fromArray', 'toArray')));

        $this->assertSame([], $class::serialize(new ScalarRendererValue([]), '/value'));
        $this->assertStringNotContainsString('is_array($value)', $code);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/value');
        $class::serialize(new ScalarRendererValue(['key' => 'value']), '/value');
    }

    public function testInterfaceReturnStillChecksTheActualObjectCarrier(): void
    {
        [$class] = $this->load($this->conversion(ScalarConversionKind::External, ['object'], new PhpType(ScalarRendererValue::class), external: $this->mapping('fromObject', 'toInterface')));
        $object = new ScalarRendererObjectValue;

        $this->assertSame($object, $class::serialize(new ScalarRendererValue($object), '/value'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/value');
        $class::serialize(new ScalarRendererValue(new ScalarRendererOtherObject), '/value');
    }

    /**
     * Create a checked external method description without executing a factory.
     */
    private function mapping(string $factory, string $serializer): ExternalTypeMapping
    {
        return new ExternalTypeMapping(
            ScalarRendererValue::class,
            ExternalMethod::resolve(ScalarRendererValue::class, $factory, true, 1, '/sdk.php'),
            ExternalMethod::resolve(ScalarRendererValue::class, $serializer, false, 0, '/sdk.php'),
            false,
            [],
        );
    }

    /**
     * Retain a conversion model without coupling emission tests to source normalization.
     */
    private function conversion(ScalarConversionKind $kind, ?array $kinds, PhpType $type, ?string $format = null, ?EnumShape $enum = null, ?ExternalTypeMapping $external = null): ScalarConversion
    {
        $source = SourceNode::from(true, new SourcePointer('/sdk.php', 'default', '/api.json', ''));
        $use = new SchemaUse(new SourceTarget($source, new SourceAddress('/api.json', '')), SchemaDirection::Output);
        $node = new SchemaNode(new SchemaComposition($use, $kinds, [], []), $external, null, null, [], [], $kinds, $enum);

        return new ScalarConversion($node, $kind, $kinds, $type, $format);
    }

    /**
     * Parse and execute generated methods in isolated temporary files.
     */
    private function load(ScalarConversion $conversion): array
    {
        $name = __NAMESPACE__ . '\Fixture' . hash('xxh128', $this->nameWithDataSet());
        $namespace = new PhpNamespace($name);
        $type = $namespace->addClass('Codec');
        $emitter = new ScalarRenderer($namespace, $name, (new TypeMapping)->freeze($this->packageLayout(), []));

        foreach (['hydrate', 'serialize'] as $method) {
            $body = $emitter->{$method}($conversion);
            $function = $type->addMethod($method)->setStatic()->setReturnType($method === 'hydrate' ? $conversion->type->native : 'mixed');
            $function->addParameter('value')->setType('mixed');
            $function->addParameter('pointer')->setType('string');
            $function->setBody($body);
        }

        $source = $conversion->node->composition->use->source->node;
        $artifacts = (new WireGenerator)->generate($name, $source, ...$emitter->helpers());
        if ($artifacts === []) {
            $artifacts[] = (new WireGenerator)->exception($name, $source);
        }

        $artifacts[] = new GeneratedType(ArtifactKind::Support, $name . '\Codec', 'Codec.php', $namespace, $type, $source);
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        foreach ($artifacts as $artifact) {
            $path = $this->tempDir . '/' . $artifact->path();
            $this->files->ensureDirectoryExists(dirname($path));
            $code = $renderer->render($artifact);
            $this->files->put($path, $code);
            require $path;
        }

        return [$name . '\Codec', $code];
    }
}

enum ScalarRendererStatus: string
{
    case Ready = 'ready';
}

class ScalarRendererValue
{
    /**
     * Retain the adapter's received value for identity checks.
     */
    public function __construct(public mixed $value)
    {
    }

    /**
     * Receive an unchanged decoded object.
     */
    public static function fromObject(stdClass $value): self
    {
        return new self($value);
    }

    /**
     * Receive an array without changing nested values.
     */
    public static function fromArray(array $value): self
    {
        return new self($value);
    }

    /**
     * Exercise an unproved and invalid factory result.
     */
    public static function wrongResult(string $value): mixed
    {
        return $value;
    }

    /**
     * Expose a factory whose domain argument cannot be a decoded JSON value.
     */
    public static function fromDomainObject(self $value): self
    {
        return $value;
    }

    /**
     * Receive an integer normalized by the wire boundary.
     */
    public static function fromInteger(int $value): self
    {
        return new self($value);
    }

    /**
     * Receive a wire number through a native numeric parameter.
     */
    public static function fromFloat(float $value): self
    {
        return new self($value);
    }

    /**
     * Guarantee an integer result from a static serializer.
     */
    public static function toInteger(self $value): int
    {
        return $value->value;
    }

    /**
     * Return a natively guaranteed object.
     */
    public function toObject(): stdClass
    {
        return $this->value;
    }

    /**
     * Guarantee either supported carrier for a known object schema.
     *
     * @return array<array-key, mixed>|stdClass
     */
    public function toObjectOrArray(): array|stdClass
    {
        return $this->value;
    }

    /**
     * Return either a numeric value or a collection from a single typed adapter.
     */
    public function toNumberOrArray(): int|array
    {
        return $this->value;
    }

    /**
     * Return a float whose finiteness is not guaranteed by PHP.
     */
    public function toFloat(): float
    {
        return $this->value;
    }

    /**
     * Return an array whose key shape is not guaranteed by PHP.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->value;
    }

    /**
     * Return an interface that does not prove a particular JSON carrier.
     */
    public function toInterface(): ScalarRendererObject
    {
        return $this->value;
    }

    /**
     * Return a value that requires runtime kind checks.
     */
    public function toValue(): mixed
    {
        return $this->value;
    }
}

interface ScalarRendererObject
{
}

class ScalarRendererObjectValue extends stdClass implements ScalarRendererObject
{
}

class ScalarRendererOtherObject implements ScalarRendererObject
{
}
