<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use Carbon\Exceptions\ImmutableException;
use Hypervel\SdkGenerator\Generation\Artifacts\WireGenerator;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tests\SdkGenerator\TestCase;
use JsonException;
use PhpParser\ParserFactory;
use RuntimeException;
use stdClass;

use function array_keys;
use function dirname;
use function json_encode;

class WireGeneratorTest extends TestCase
{
    public function testNarrowersPreserveValidValuesAndRejectWrongWireKinds(): void
    {
        $namespace = __NAMESPACE__ . '\NarrowerFixture';
        $wire = $this->loadWire($namespace, 'object', 'list', 'string', 'boolean', 'number', 'integer', 'tag');
        $exception = $namespace . '\Exceptions\HydrationException';
        $object = (object) ['id' => 1];
        $accepted = [
            ['object', $object, $object],
            ['list', [], []],
            ['list', [null, false, $object], [null, false, $object]],
            ['string', '', ''],
            ['string', '200', '200'],
            ['boolean', false, false],
            ['boolean', true, true],
            ['integer', 1.0, 1],
            ['integer', -0.0, 0],
            ['integer', 9_007_199_254_740_991.0, 9_007_199_254_740_991],
            ['integer', -9_007_199_254_740_991.0, -9_007_199_254_740_991],
            ['integer', PHP_INT_MAX, PHP_INT_MAX],
            ['integer', PHP_INT_MIN, PHP_INT_MIN],
            ['number', 1, 1.0],
            ['number', 1.5, 1.5],
            ['tag', '1.0', '1.0'], ['tag', 1.0, '1'], ['tag', 1, '1'],
            ['tag', true, 'true'], ['tag', false, 'false'], ['tag', -0.0, '-0'],
        ];

        foreach ($accepted as [$method, $value, $expected]) {
            $this->assertSame($expected, $wire::{$method}($value, '/value'), $method);
        }

        $rejected = [
            ['object', []], ['object', ['id' => 1]], ['object', null],
            ['list', (object) []], ['list', ['id' => 1]], ['list', [1 => 'one']],
            ['string', null], ['string', 200], ['boolean', 0], ['boolean', 'false'],
            ['integer', '1'], ['integer', true], ['integer', 1.5],
            ['integer', 9_007_199_254_740_992.0], ['integer', (float) PHP_INT_MAX],
            ['integer', INF], ['integer', NAN], ['number', INF], ['number', NAN],
            ['number', '1'], ['number', false],
            ['tag', null], ['tag', []], ['tag', (object) []], ['tag', INF], ['tag', NAN],
        ];

        foreach ($rejected as [$method, $value]) {
            try {
                $wire::{$method}($value, '/items/2/a~1b');
            } catch (RuntimeException $error) {
                $this->assertInstanceOf($exception, $error);
                $this->assertStringContainsString('/items/2/a~1b', $error->getMessage());

                continue;
            }

            $this->fail("{$method} accepted an invalid wire value.");
        }

        $this->assertSame('-0.0', json_encode($wire::number(-0.0, ''), JSON_PRESERVE_ZERO_FRACTION));
    }

    public function testJsonDecoderPreservesNestedContainerKindsAndChainsSyntaxErrors(): void
    {
        $namespace = __NAMESPACE__ . '\DecoderFixture';
        $wire = $this->loadWire($namespace, 'decode', 'number');
        $exception = $namespace . '\Exceptions\HydrationException';
        $value = $wire::decode('{"empty":{},"items":[],"0":"zero"}', '');

        $this->assertInstanceOf(stdClass::class, $value);
        $this->assertInstanceOf(stdClass::class, $value->empty);
        $this->assertSame([], $value->items);
        $this->assertSame('zero', $value->{'0'});
        $this->assertNull($wire::decode('null', ''));
        $this->assertSame(1.0, $wire::decode('1.0', ''));

        try {
            $wire::decode('{broken', '/record');
        } catch (RuntimeException $error) {
            $this->assertInstanceOf($exception, $error);
            $this->assertInstanceOf(JsonException::class, $error->getPrevious());
            $this->assertStringContainsString('/record', $error->getMessage());
            $this->expectException($exception);
            $wire::number($wire::decode('1e400', ''), '');

            return;
        }

        $this->fail('Invalid JSON was accepted.');
    }

    public function testOnlyRequestedHelpersAreEmittedInStableOrder(): void
    {
        $generator = new WireGenerator;
        $source = $this->source();
        $withoutHelpers = $generator->generate('Example\Sdk', $source);
        $this->assertCount(1, $withoutHelpers);
        $this->assertSame('Exceptions/HydrationException.php', $withoutHelpers[0]->path());
        $first = $generator->generate('Example\Sdk', $source, 'string', 'integer', 'string');
        $second = $generator->generate('Example\Sdk', $source, 'integer', 'string');
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        $this->assertSame(['integer', 'string'], array_keys($first[1]->type()->getMethods()));
        $this->assertSame($renderer->render($first[1]), $renderer->render($second[1]));
        $this->assertSame(['HydrationException' => 'Example\Sdk\Exceptions\HydrationException'], $first[1]->namespace()->getUses());
    }

    public function testDateHydrationPreservesOffsetsAndMicrosecondsAndReportsInvalidValues(): void
    {
        $namespace = __NAMESPACE__ . '\DateFixture';
        $wire = $this->loadWire($namespace, 'date', 'dateTime');
        $exception = $namespace . '\Exceptions\HydrationException';
        $values = [
            ['date', '2024-02-29', '2024-02-29T00:00:00.000000+00:00'],
            ['dateTime', '2026-09-19T23:59:59Z', '2026-09-19T23:59:59.000000+00:00'],
            ['dateTime', '2026-09-19t23:59:59z', '2026-09-19T23:59:59.000000+00:00'],
            ['dateTime', '2026-09-19T23:59:59.1-03:30', '2026-09-19T23:59:59.100000-03:30'],
            ['dateTime', '2026-09-19T23:59:59.123456+02:30', '2026-09-19T23:59:59.123456+02:30'],
            ['dateTime', '2015-01-06T15:47:31.485331387Z', '2015-01-06T15:47:31.485331+00:00'],
            ['dateTime', '2026-09-19t23:59:59.1234567-03:30', '2026-09-19T23:59:59.123456-03:30'],
        ];

        foreach ($values as [$method, $value, $expected]) {
            $date = $wire::{$method}($value, '/created_at');
            $this->assertInstanceOf(CarbonImmutable::class, $date);
            $this->assertSame($expected, $date->format('Y-m-d\TH:i:s.uP'));

            try {
                $date->day = 20;
            } catch (ImmutableException) {
                $this->assertSame($expected, $date->format('Y-m-d\TH:i:s.uP'));

                continue;
            }

            $this->fail('A hydrated immutable date accepted property mutation.');
        }

        foreach ([
            ['date', null], ['date', ''], ['date', 'tomorrow'], ['date', '2023-02-29'],
            ['date', '2026-09-19T00:00:00Z'], ['date', "2026-09-19\0"],
            ['dateTime', 123], ['dateTime', '2026-09-19'], ['dateTime', '2026-09-19T00:00:00'],
            ['dateTime', '2026-09-19T00:00:00.123456x7Z'],
        ] as [$method, $value]) {
            try {
                $wire::{$method}($value, '/records/2/date');
            } catch (RuntimeException $error) {
                $this->assertInstanceOf($exception, $error);
                $this->assertStringContainsString('/records/2/date', $error->getMessage());

                continue;
            }

            $this->fail("{$method} accepted an invalid or unrepresentable date.");
        }
    }

    /**
     * Parse and load the generated exception and support class from isolated files.
     */
    private function loadWire(string $namespace, string ...$methods): string
    {
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        foreach ((new WireGenerator)->generate($namespace, $this->source(), ...$methods) as $artifact) {
            $path = $this->tempDir . '/' . $artifact->path();
            $this->files->makeDirectory(dirname($path), recursive: true);
            $this->files->put($path, $renderer->render($artifact));
            require $path;
        }

        return $namespace . '\Support\Wire';
    }

    /**
     * Identify the SDK entry that owns generated support artifacts.
     */
    private function source(): SourceNode
    {
        return SourceNode::from(true, new SourcePointer('/sdk.php', 'default', '/api.json', ''));
    }
}
