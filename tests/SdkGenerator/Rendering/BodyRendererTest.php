<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Rendering;

use GuzzleHttp\Psr7\Utils;
use Hypervel\Data\Optional;
use Hypervel\Saloon\Data\MultipartValue;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\Artifacts\DataGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\EnumGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\FormGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\ParameterGenerator;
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
use Hypervel\SdkGenerator\Rendering\BodyRenderer;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use InvalidArgumentException;
use Nette\PhpGenerator\PhpNamespace;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

use function array_push;
use function dirname;
use function hash;

class BodyRendererTest extends TestCase
{
    public function testJsonBodiesKeepOmissionNullAndContainerKindsSeparate(): void
    {
        [$class] = $this->generate('application/problem+json; charset=utf-8', true);
        $omitted = $this->request(new $class);
        $this->assertSame('', (string) $omitted->getBody());
        $this->assertFalse($omitted->hasHeader('Content-Type'));

        foreach ([[null, 'null'], [(object) [], '{}'], [[], '[]'], [false, 'false'], [0, '0'], ['', '""']] as [$value, $expected]) {
            $request = $this->request(new $class(body: $value));
            $this->assertSame($expected, (string) $request->getBody());
            $this->assertSame('application/problem+json; charset=utf-8', $request->getHeaderLine('Content-Type'));
        }

        $replacement = (new $class)->withBody('override', 'text/plain');
        $this->assertSame('override', (string) $this->request($replacement)->getBody());
    }

    public function testJsonDtoBodiesUseWireNamesAndOmitOnlyOptionalProperties(): void
    {
        [$class, $context] = $this->generate('application/json', [
            'type' => 'object', 'properties' => [
                'display.name' => ['type' => 'string'],
                'enabled' => ['type' => 'boolean'],
            ], 'additionalProperties' => false,
        ], true);
        $body = $context->classes->get($context->model->sources['default']->operations[0]->body->schema)->className;
        $input = new $body(displayName: 'name', enabled: false);

        $this->assertSame('{"display.name":"name","enabled":false}', (string) $this->request(new $class(body: $input))->getBody());
        $this->assertSame('{}', (string) $this->request(new $class(body: new $body))->getBody());
        $this->assertInstanceOf(Optional::class, (new $body)->displayName);
    }

    public function testObjectAlternativeBodiesUseEachTypedArmAndKeepOuterFields(): void
    {
        [$class, $context] = $this->generate('application/json', [
            'type' => 'object', 'properties' => ['region' => ['type' => 'string']], 'required' => ['region'],
            'oneOf' => [
                ['properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
                ['properties' => ['names' => ['type' => 'array', 'items' => ['type' => 'string']]], 'required' => ['names']],
            ],
        ], true);
        $root = $context->model->sources['default']->operations[0]->body->schema;
        $arms = $context->schema($root)->alternatives;
        $single = $context->classes->get($arms[0])->className;
        $multiple = $context->classes->get($arms[1])->className;

        $this->assertSame($single . '|' . $multiple, $context->types->resolve($root)->native);
        $this->assertJsonStringEqualsJsonString('{"name":"web","region":"ams3"}', (string) $this->request(new $class(body: new $single(name: 'web', region: 'ams3')))->getBody());
        $this->assertJsonStringEqualsJsonString('{"names":["web","worker"],"region":"ams3"}', (string) $this->request(new $class(body: new $multiple(names: ['web', 'worker'], region: 'ams3')))->getBody());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('/names/0');
        $this->request(new $class(body: new $multiple(names: [false], region: 'ams3')));
    }

    #[DataProvider('textBodies')]
    public function testTextAndXmlBodiesKeepCallerBytes(string $media, string $value): void
    {
        [$class] = $this->generate($media, ['type' => 'string']);
        $request = $this->request(new $class(body: $value));

        $this->assertSame($value, (string) $request->getBody());
        $this->assertSame($media, $request->getHeaderLine('Content-Type'));
        $this->assertSame('', (string) $this->request(new $class(body: ''))->getBody());
        $this->assertFalse($this->request(new $class)->hasHeader('Content-Type'));
    }

    /**
     * Keep non-JSON media independent of JSON string encoding.
     */
    public static function textBodies(): iterable
    {
        yield 'text' => ['text/plain', 'null'];
        yield 'xml' => ['application/xml', '<message>hello &amp; goodbye</message>'];
    }

    public function testStreamBodiesKeepTheOriginalStreamAndSupportRawStrings(): void
    {
        [$class] = $this->generate('application/octet-stream', true);
        $stream = Utils::streamFor('payload');
        $stream->seek(2);
        $request = new $class(body: $stream);

        $this->assertSame($stream, $request->body());
        $this->assertSame(2, $stream->tell());
        $this->assertSame('raw', (string) $this->request(new $class(body: 'raw'))->getBody());
        $this->assertSame('application/octet-stream', $this->request(new $class(body: ''))->getHeaderLine('Content-Type'));
        $this->assertFalse($this->request(new $class)->hasHeader('Content-Type'));
    }

    public function testUrlEncodedBodyKeepsRepeatedPairsAndPresentEmptyForm(): void
    {
        [$class, $context] = $this->generate('application/x-www-form-urlencoded', [
            'type' => 'object', 'properties' => ['tags' => ['type' => 'array', 'items' => ['type' => 'string']]],
            'additionalProperties' => false,
        ]);
        $form = $context->classes->forms()[0]->className;

        $this->assertSame('tags=a+b&tags=c%26d', (string) $this->request(new $class(body: new $form(tags: ['a b', 'c&d'])))->getBody());
        $empty = $this->request(new $class(body: new $form));
        $this->assertSame('', (string) $empty->getBody());
        $this->assertSame('application/x-www-form-urlencoded', $empty->getHeaderLine('Content-Type'));
        $this->assertFalse($this->request(new $class)->hasHeader('Content-Type'));
    }

    public function testMultipartBodyRepositoryOwnsItsBoundaryAndPresence(): void
    {
        [$class, $context] = $this->generate('multipart/form-data', [
            'type' => 'object', 'properties' => ['file' => ['type' => 'string', 'contentEncoding' => 'base64']],
            'additionalProperties' => false,
        ]);
        $form = $context->classes->forms()[0]->className;
        $carrier = new MultipartValue('file', 'raw bytes', 'data.txt', ['X-Custom' => 'value']);
        $request = $this->request(new $class(body: new $form(file: $carrier)));
        $content = (string) $request->getBody();

        $this->assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('name="file"; filename="data.txt"', $content);
        $this->assertStringContainsString('raw bytes', $content);
        $this->assertStringContainsString('x-custom: value', $content);
        $this->assertTrue($this->request(new $class(body: new $form))->hasHeader('Content-Type'));
        $this->assertFalse((new $class)->hasBody());
        $this->assertFalse($this->request(new $class)->hasHeader('Content-Type'));
    }

    /**
     * Resolve the actual Saloon body and headers without a network transport.
     */
    private function request(Request $request): RequestInterface
    {
        $connector = new class extends Connector {
            /**
             * Resolve the test API origin.
             */
            public function resolveBaseUrl(): string
            {
                return 'https://api.test';
            }
        };

        return (new PendingRequest($connector, $request))->toPsrRequest();
    }

    /**
     * Load generated bodies and their real data/form dependencies.
     */
    private function generate(string $media, array|bool $schema, bool $required = false): array
    {
        $namespace = __NAMESPACE__ . '\Generated' . hash('xxh128', $this->nameWithDataSet());
        $layout = $this->packageLayout($namespace);
        $this->writeDocument('api.json', [
            'openapi' => '3.1.2', 'info' => ['title' => 'Bodies', 'version' => '1'],
            'paths' => ['/body' => ['post' => ['operationId' => 'sendBody',
                'requestBody' => ['required' => $required, 'content' => [$media => ['schema' => $schema]]],
                'responses' => ['204' => ['description' => 'Accepted']],
            ]]],
        ]);
        $definition = SdkDefinition::make('api.json', $namespace)->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $data = new DataGenerator($context);
        $forms = new FormGenerator($context);
        $enums = new EnumGenerator($names);
        $artifacts = [];

        foreach ($classes->all() as $class) {
            $artifacts[] = $class->kind === ArtifactKind::Enum
                ? $enums->generate($class->className, $class->path, $class->node->enum, $class->primary)
                : $data->generate($class);
        }

        foreach ($classes->forms() as $form) {
            $artifacts[] = $forms->generate($form);
        }

        $operation = $model->sources['default']->operations[0];
        $scope = new PhpNamespace($namespace);
        $class = $scope->addClass('ExampleRequest')->setExtends(Request::class);
        $class->addProperty('method', Method::POST)->setProtected()->setType(Method::class);
        $constructor = $class->addMethod('__construct');
        $values = new ValueRenderer($context, $scope, $class);
        $body = new BodyRenderer($context, $scope, $values, $operation->body);
        $overrides = $body->render($class, $constructor);
        $class->addMethod('resolveEndpoint')->setReturnType('string')->setBody("return '/body';");
        $class->addMethod('defaultHeaders')->setProtected()->setReturnType('array')
            ->setBody("\$headers = [];\n" . $body->headers() . "\nreturn \$headers;");
        $artifacts[] = new GeneratedType(
            ArtifactKind::Request,
            $namespace . '\ExampleRequest',
            'ExampleRequest.php',
            $scope,
            $class,
            $operation->source->rawSource->node,
            methodOverrides: ['resolveEndpoint', 'defaultHeaders', ...$overrides],
            propertyOverrides: ['method'],
        );
        $source = $model->sources['default']->entry->node;
        $parameters = (new ParameterGenerator)->generate($namespace, $source, ...$forms->parameterHelpers());

        if ($parameters !== null) {
            $artifacts[] = $parameters;
        }

        array_push($artifacts, ...(new WireGenerator)->generate($namespace, $source, ...$data->helpers(), ...$forms->helpers(), ...$values->helpers()));
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        foreach ($artifacts as $artifact) {
            $path = $this->tempDir . '/' . $artifact->path();
            $this->files->ensureDirectoryExists(dirname($path));
            $this->files->put($path, $renderer->render($artifact));
            require $path;
        }

        return [$namespace . '\ExampleRequest', $context];
    }
}
