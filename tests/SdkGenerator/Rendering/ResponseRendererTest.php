<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Rendering;

use Generator;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\SdkGenerator\Definition\ExternalType;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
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
use Hypervel\SdkGenerator\Rendering\ResponseRenderer;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\Fixtures\ExternalSdk\Value;
use Hypervel\Tests\SdkGenerator\TestCase;
use JsonException;
use Nette\PhpGenerator\PhpNamespace;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SimpleXMLElement;

use function array_push;
use function dirname;
use function hash;
use function iterator_to_array;
use function str_repeat;
use function substr_count;

class ResponseRendererTest extends TestCase
{
    public function testStatusSelectionKeepsExcludedDeclarationsAndBodylessGuards(): void
    {
        $responses = [
            '200' => $this->content('application/json', ['type' => 'integer']),
            '201' => $this->content('application/json', ['type' => 'string']),
            '2XX' => $this->content('application/json', ['type' => 'boolean']),
            '400' => $this->content('application/json', ['type' => 'integer']),
            '401' => $this->content('application/json', ['type' => 'integer']),
            '404' => ['description' => 'Excluded'],
            'default' => $this->content('text/plain', ['type' => 'string']),
        ];
        [$request] = $this->generate($responses, ResponseMapping::make()->statuses(200, 400, 401, '2XX', 'default'));

        $this->assertSame(1, $request->createDtoFromResponse($this->response(200, '1.0')));
        $this->assertFalse($request->createDtoFromResponse($this->response(202, 'false')));
        $this->assertNull($request->createDtoFromResponse($this->response(204, 'not decoded', 'unexpected/type')));
        $this->assertNull($request->createDtoFromResponse($this->response(304, 'not decoded', 'unexpected/type')));
        $this->assertSame('error', $request->createDtoFromResponse($this->response(500, 'error', 'text/plain')));
        $this->assertSame(4, $request->createDtoFromResponse($this->response(400, '4')));
        $this->assertSame(5, $request->createDtoFromResponse($this->response(401, '5')));
        $this->assertSame(2, substr_count($this->files->get($this->tempDir . '/ExampleRequest.php'), 'return Wire::integer('));

        foreach ([101, 201, 404] as $status) {
            try {
                $request->createDtoFromResponse($this->response($status, 'null'));
                $this->fail('An excluded response must not fall through.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Unexpected response status [' . $status . '].', $exception->getMessage());
            }
        }
    }

    #[DataProvider('responseMedia')]
    public function testMediaSelectionHonorsConcreteBoundsAndExcludedParameters(string $actual, bool $accepted): void
    {
        [$request, $accept] = $this->generate(['200' => ['description' => 'Value', 'content' => [
            'application/*' => ['schema' => ['type' => 'integer']],
            'application/json; profile="other;v=1"' => ['schema' => ['type' => 'string']],
        ]]], ResponseMapping::make()->media('application/json; charset=utf-8'));
        $this->assertSame('application/json; charset=utf-8', $accept);

        if (! $accepted) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Unexpected response media');
        }

        $this->assertSame(7, $request->createDtoFromResponse($this->response(200, '7', $actual)));
    }

    /**
     * Exercise parameter quoting, charset case and competing declaration precedence.
     */
    public static function responseMedia(): iterable
    {
        yield 'extra parameter' => ['APPLICATION/JSON; Charset="UTF-8"; profile=own', true];
        yield 'competing parameter' => ['application/json; charset=utf-8; profile="other;v=1"', false];
        yield 'wrong charset' => ['application/json; charset=ascii', false];
        yield 'wrong concrete type' => ['application/xml; charset=utf-8', false];
        yield 'missing header' => ['', false];
    }

    public function testOrdinaryJsonExcludesTheWatchRepresentation(): void
    {
        [$request] = $this->generate(['200' => ['description' => 'Value', 'content' => [
            'application/json' => ['schema' => ['type' => 'integer']],
            'application/json;stream=watch' => ['schema' => ['type' => 'string']],
        ]]], ResponseMapping::make()->media('application/json'));

        $this->assertSame(7, $request->createDtoFromResponse($this->response(200, '7', 'application/json;charset=utf-8')));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected response media');
        $request->createDtoFromResponse($this->response(200, '7', 'application/json;stream="watch"'));
    }

    #[DataProvider('streamMedia')]
    public function testExplicitStreamsKeepDeclaredMediaBoundsWithoutReadingTheBody(string $actual, bool $accepted, bool $selectCsv = false): void
    {
        $content = ['description' => 'Export', 'content' => [
            'application/json' => ['schema' => ['$ref' => 'missing.json']],
            'text/csv; charset=utf-8' => (object) [],
        ]];
        $mapping = ResponseMapping::make()->stream();

        if ($selectCsv) {
            $mapping->media('text/csv; charset=utf-8');
        }

        [$request, $accept] = $this->generate(['200' => $content, '201' => $content], $mapping);
        $this->assertSame($selectCsv ? 'text/csv; charset=utf-8' : 'application/json, text/csv; charset=utf-8', $accept);
        $stream = new PumpStream(static function (): never {
            throw new RuntimeException('The raw body must not be read.');
        });
        $response = new Response(new PsrResponse(200, ['Content-Type' => $actual], $stream));

        if (! $accepted) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Unexpected response media');
        }

        $this->assertSame($stream, $request->createDtoFromResponse($response));
    }

    /**
     * Cover combined raw bounds and an explicit representation preference.
     */
    public static function streamMedia(): iterable
    {
        yield 'json' => ['application/json', true];
        yield 'csv' => ['text/csv; Charset="UTF-8"; profile=export', true];
        yield 'wrong charset' => ['text/csv; charset=ascii', false];
        yield 'undeclared' => ['application/xml', false];
        yield 'missing header' => ['', false];
        yield 'selected csv' => ['text/csv; charset=utf-8', true, true];
        yield 'excluded json' => ['application/json', false, true];
    }

    #[DataProvider('missingStreamMedia')]
    public function testAbsentStreamMediaUsesOctetStreamWithinTheSelectedBounds(string $media, ?string $excluded, bool $accepted, bool $emptyHeader = false): void
    {
        $content = [$media => (object) []];

        if ($excluded !== null) {
            $content[$excluded] = (object) [];
        }

        [$request] = $this->generate(['200' => ['description' => 'Raw', 'content' => $content]], ResponseMapping::make()->stream()->media($media));
        $stream = new PumpStream(static function (): never {
            throw new RuntimeException('The raw body must not be read.');
        });
        $response = new Response(new PsrResponse(200, $emptyHeader ? ['Content-Type' => ''] : [], $stream));

        if (! $accepted) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Unexpected response media');
        }

        $this->assertSame($stream, $request->createDtoFromResponse($response));
    }

    /**
     * Keep raw fallback subject to concrete types, parameters and competing declarations.
     */
    public static function missingStreamMedia(): iterable
    {
        yield 'wildcard' => ['*/*', null, true];
        yield 'octet stream' => ['application/octet-stream', null, true];
        yield 'different type' => ['text/plain', null, false];
        yield 'preferred concrete declaration' => ['*/*', 'application/octet-stream', true];
        yield 'unmatched parameter exclusion' => ['*/*', '*/*;profile=other', true];
        yield 'required parameter' => ['application/octet-stream;profile=selected', null, false];
        yield 'present empty header' => ['*/*', null, false, true];
    }

    public function testServedAsDiscardsAnExcludedAlternativeWithoutLosingTheExactDeclaration(): void
    {
        [$request] = $this->generate(['200' => ['description' => 'Raw', 'content' => [
            '*/*' => (object) [],
            'application/*' => (object) [],
            'application/json' => (object) [],
        ]]], ResponseMapping::make()->stream()->servedAs('application/json'));
        $response = $this->response(200, 'raw', 'application/json');

        $this->assertSame($response->stream(), $request->createDtoFromResponse($response));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected response media');
        $request->createDtoFromResponse($this->response(200, 'raw', 'application/xml'));
    }

    public function testServedAsCannotExcludeEverySelectedAlternative(): void
    {
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('exclude every configured Content-Type');
        $this->generate(['200' => ['description' => 'Raw', 'content' => [
            'application/*' => (object) [],
            'application/json' => (object) [],
        ]]], ResponseMapping::make()->stream()->media('application/*;profile=selected')->servedAs('application/json'));
    }

    public function testEnvelopeUsesLiteralMembersAndContainerPointers(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a/b' => ['type' => 'array', 'items' => [
            'type' => 'object', 'properties' => ['' => ['type' => ['integer', 'null']]],
        ]]]];
        [$request] = $this->generate(['200' => $this->content('application/json', $schema)], ResponseMapping::make()->path(['a/b', 0, '']));
        $this->assertSame(3, $request->createDtoFromResponse($this->response(200, '{"a/b":[{"":3}]}')));
        $this->assertNull($request->createDtoFromResponse($this->response(200, '{"a/b":[{"":null}]}')));

        foreach ([['{}', 'Missing required value at [/a~1b].'], ['{"a/b":null}', 'Expected list at [/a~1b].'], ['{"a/b":[{}]}', 'Missing required value at [/a~1b/0/].']] as [$body, $message]) {
            try {
                $request->createDtoFromResponse($this->response(200, $body));
                $this->fail('Extraction must require the selected member.');
            } catch (RuntimeException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    public function testJsonDtoListsHydrateAndMalformedJsonRetainsItsCause(): void
    {
        [$request] = $this->generate(['200' => $this->content('application/json', ['type' => 'array', 'items' => [
            'type' => 'object', 'properties' => ['wire.name' => ['type' => 'string']], 'required' => ['wire.name'], 'additionalProperties' => false,
        ]])]);
        $result = $request->createDtoFromResponse($this->response(200, '[{"wire.name":"name"}]'));
        $this->assertSame('name', $result[0]->wireName);

        try {
            $request->createDtoFromResponse($this->response(200, '{'));
            $this->fail('Malformed JSON must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Invalid JSON at [].', $exception->getMessage());
            $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
        }
    }

    public function testSchemalessExternalMappingChecksTheFactoryArgument(): void
    {
        $mapping = ExternalType::make(Value::class)->providedBy('test/values')->hydrateUsing(Value::class, 'fromString')->serializeUsing('toString');
        [$request] = $this->generate(null, ResponseMapping::make()->media('application/json')->type($mapping));
        $this->assertSame('value', $request->createDtoFromResponse($this->response(200, '"value"'))->value);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Value is incompatible with the mapped factory at [].');
        $request->createDtoFromResponse($this->response(200, 'false'));
    }

    public function testSchemalessNativeMappingUsesWireIntegerConversion(): void
    {
        [$request] = $this->generate(null, ResponseMapping::make()->media('application/json')->type('int|null'));
        $this->assertSame(1, $request->createDtoFromResponse($this->response(200, '1e0')));
        $this->assertNull($request->createDtoFromResponse($this->response(200, 'null')));
        $this->expectException(RuntimeException::class);
        $request->createDtoFromResponse($this->response(200, '"1"'));
    }

    public function testTextXmlAndRawResponsesKeepTheirCodecContracts(): void
    {
        [$request] = $this->generate([
            '200' => $this->content('text/plain', ['type' => ['string', 'null']]),
            '201' => $this->content('application/xml'),
            '202' => $this->content('application/octet-stream'),
            '204' => ['description' => 'Empty'],
        ]);

        foreach (['', 'null', '1'] as $value) {
            $this->assertSame($value, $request->createDtoFromResponse($this->response(200, $value, 'text/plain; charset=utf-8')));
        }

        $xml = $request->createDtoFromResponse($this->response(201, '<root/>', 'application/xml'));
        $this->assertInstanceOf(SimpleXMLElement::class, $xml);
        $this->assertSame('root', $xml->getName());
        $response = $this->response(202, 'raw', 'application/octet-stream');
        $this->assertSame($response->stream(), $request->createDtoFromResponse($response));
        $this->assertSame(0, $response->stream()->tell());
        $this->assertNull($request->createDtoFromResponse($this->response(204, 'unused')));
    }

    public function testUndescribedResponsesKeepEvenEmptyBodiesAsStreams(): void
    {
        [$request] = $this->generate(null);
        $response = $this->response(204, '');
        $this->assertSame($response->stream(), $request->createDtoFromResponse($response));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected response status [404].');
        $request->createDtoFromResponse($this->response(404, ''));
    }

    public function testJsonLinesReturnsALazyGeneratorWithPerRecordConversion(): void
    {
        [$request] = $this->generate(['200' => $this->content('application/x-ndjson', ['type' => 'integer'])], ResponseMapping::make()->jsonLines());
        $reads = 0;
        $stream = new PumpStream(static function () use (&$reads): string|false {
            return match (++$reads) {
                1 => "1\n" . str_repeat(' ', 8190),
                2 => "\n2.0\n\"bad\"\n",
                default => false,
            };
        });
        $response = new Response(new PsrResponse(200, ['Content-Type' => 'application/x-ndjson'], $stream));
        $records = $request->createDtoFromResponse($response);
        $this->assertInstanceOf(Generator::class, $records);
        $this->assertSame(0, $reads);
        $this->assertSame(1, $records->current());
        $this->assertSame(1, $reads);
        $records->next();
        $this->assertSame(2, $records->current());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected integer at [].');
        $records->next();
    }

    #[DataProvider('bigIntegerModes')]
    public function testBigIntegerDecodingIsResponseLocal(bool $enabled, bool $lines): void
    {
        $mapping = ResponseMapping::make()->type('mixed')->bigIntegersAsStrings($enabled);
        $media = $lines ? 'application/x-ndjson' : 'application/json';

        if ($lines) {
            $mapping->jsonLines();
        }

        [$request] = $this->generate([
            '200' => $this->content($media),
            '204' => ['description' => 'Empty'],
        ], $mapping);
        $json = '{"serial":278969561018901340486471282831158785578,"small":42,"fraction":1.5,"text":"123"}';
        $result = $request->createDtoFromResponse($this->response(200, $json, $media));

        if ($lines) {
            $this->assertInstanceOf(Generator::class, $result);
            $result = iterator_to_array($result)[0];
        }

        $this->assertSame($enabled ? '278969561018901340486471282831158785578' : 2.7896956101890133e38, $result->serial);
        $this->assertSame(42, $result->small);
        $this->assertSame(1.5, $result->fraction);
        $this->assertSame('123', $result->text);
        $this->assertNull($request->createDtoFromResponse($this->response(204, 'unused')));
    }

    /**
     * Keep ordinary and record-stream decoding consistent without changing defaults.
     */
    public static function bigIntegerModes(): iterable
    {
        yield 'JSON default' => [false, false];
        yield 'JSON exact' => [true, false];
        yield 'JSON lines default' => [false, true];
        yield 'JSON lines exact' => [true, true];
    }

    /**
     * Build an actual Saloon response without invoking a network sender.
     */
    private function response(int $status, string $body, string $media = 'application/json'): Response
    {
        return new Response(new PsrResponse($status, ['Content-Type' => $media], $body));
    }

    /**
     * Describe one response representation with an optional source schema.
     */
    private function content(string $media, ?array $schema = null): array
    {
        return ['description' => 'Value', 'content' => [$media => $schema === null ? (object) [] : ['schema' => $schema]]];
    }

    /**
     * Load real generated requests and DTO dependencies in an isolated namespace.
     */
    private function generate(?array $responses, ?ResponseMapping $mapping = null): array
    {
        $namespace = __NAMESPACE__ . '\Responses' . hash('xxh128', $this->nameWithDataSet());
        $layout = $this->packageLayout($namespace, ['test/values' => '*']);
        $operation = ['operationId' => 'readValue'];

        if ($responses !== null) {
            $operation['responses'] = $responses;
        }

        $this->writeDocument('api.json', [
            'openapi' => '3.1.2', 'info' => ['title' => 'Responses', 'version' => '1'],
            'paths' => ['/value' => ['get' => $operation]],
        ]);
        $builder = SdkDefinition::make('api.json', $namespace);

        if ($mapping !== null) {
            $builder->response('readValue', $mapping);
        }

        $definition = $builder->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $data = new DataGenerator($context);
        $enums = new EnumGenerator($names);
        $artifacts = [];

        foreach ($classes->all() as $class) {
            $artifacts[] = $class->kind === ArtifactKind::Enum
                ? $enums->generate($class->className, $class->path, $class->node->enum, $class->primary)
                : $data->generate($class);
        }

        $operation = $model->sources['default']->operations[0];
        $scope = new PhpNamespace($namespace);
        $class = $scope->addClass('ExampleRequest')->setExtends(Request::class);
        $class->addMethod('resolveEndpoint')->setReturnType('string')->setBody("return '/value';");
        $values = new ValueRenderer($context, $scope, $class);
        $responses = new ResponseRenderer($context, $scope, $class, $values, $operation);
        $type = $responses->render();
        $class->addComment('@extends ' . Request::class . '<' . $type->document($scope) . '>');
        $artifacts[] = new GeneratedType(
            ArtifactKind::Request,
            $namespace . '\ExampleRequest',
            'ExampleRequest.php',
            $scope,
            $class,
            $operation->source->rawSource->node,
            methodOverrides: ['resolveEndpoint', 'createDtoFromResponse']
        );
        $wire = new WireGenerator;
        $helpers = [...$data->helpers(), ...$values->helpers(), ...$responses->helpers()];
        array_push($artifacts, ...($helpers === [] ? [$wire->exception($namespace, $operation->source->rawSource->node)]
            : $wire->generate($namespace, $operation->source->rawSource->node, ...$helpers)));
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        foreach ($artifacts as $artifact) {
            $path = $this->tempDir . '/' . $artifact->path();
            $this->files->ensureDirectoryExists(dirname($path));
            $this->files->put($path, $renderer->render($artifact));
            require $path;
        }

        $class = $namespace . '\ExampleRequest';

        return [new $class, $responses->accept()];
    }
}
