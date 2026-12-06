<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use Closure;
use Generator;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Config\Repository as ConfigRepository;
use Hypervel\Events\Dispatcher;
use Hypervel\Http\Client\Factory;
use Hypervel\RateLimiter\RateLimiter;
use Hypervel\Saloon\Contracts\Authenticator;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Exceptions\MissingAuthenticatorException;
use Hypervel\Saloon\Http\Auth\TokenAuthenticator;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Faking\MockClient;
use Hypervel\Saloon\Http\Faking\MockResponse;
use Hypervel\Saloon\Http\Sender;
use Hypervel\Saloon\SaloonManager;
use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Definition\ParameterMapping;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Generation\Artifacts\ParameterGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\RequestGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\WireGenerator;
use Hypervel\SdkGenerator\Generation\ExtensionMerger;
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
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

use function array_any;
use function array_fill_keys;
use function array_map;
use function array_push;
use function dirname;
use function hash;
use function iterator_to_array;
use function preg_match_all;
use function strrpos;
use function substr;

class RequestGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    public function testCompleteRequestThroughSaloonFakes(): void
    {
        [$class] = $this->generate([
            'parameters' => [
                ['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                ['name' => 'id', 'in' => 'path', 'required' => true, 'description' => 'The resource ID.', 'schema' => ['type' => 'string']],
                ['name' => 'X-Tenant', 'in' => 'header', 'description' => 'The tenant key.', 'schema' => ['type' => 'string']],
                ['name' => 'view', 'in' => 'cookie', 'schema' => ['type' => 'string']],
            ],
            'requestBody' => ['required' => true, 'description' => "The selected values.\n\nSend them in priority order.", 'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => ['type' => 'integer']]]]],
        ]);
        $constructor = new ReflectionMethod($class, '__construct');
        $this->assertSame(['id', 'body', 'tags', 'xTenant', 'view'], array_map(static fn ($parameter) => $parameter->getName(), $constructor->getParameters()));
        $comment = $constructor->getDocComment();
        preg_match_all('/@param[^\n]*\$(\w+)/', $comment, $documented);
        $this->assertSame(['id', 'body', 'tags', 'xTenant'], $documented[1]);
        $this->assertStringContainsString("\$body The selected values.\n     *\n     * Send them in priority order.\n     * @param", $comment);
        $request = new $class(id: 'a/b', body: [1, 2], tags: ['one two', 'three'], xTenant: 'tenant-a', view: 'wide');
        $fake = new MockClient([new MockResponse('7', 200, ['Content-Type' => 'application/json'])]);
        $response = $this->manager()->send(new RequestGeneratorConnector, $request, $fake);
        $sent = $response->toPsrRequest();

        $this->assertSame(Method::POST, $request->method());
        $this->assertSame('https://api.test/base/items/a%2Fb?existing=yes&tags=one%20two&tags=three', (string) $sent->getUri());
        $this->assertSame('[1,2]', (string) $sent->getBody());
        $this->assertSame('application/json', $sent->getHeaderLine('Content-Type'));
        $this->assertSame('application/json', $sent->getHeaderLine('Accept'));
        $this->assertSame('tenant-a', $sent->getHeaderLine('X-Tenant'));
        $cookie = $response->pendingRequest()->cookies()[0];
        $this->assertSame('view', $cookie['Name']);
        $this->assertSame('wide', $cookie['Value']);
        $this->assertSame('api.test', $cookie['Domain']);
        $this->assertTrue($cookie['HostOnly']);
        $this->assertTrue($cookie['Secure']);
        $this->assertSame('Bearer tenant-key', $sent->getHeaderLine('Authorization'));
        $this->assertSame(7, $response->dtoOrFail());
        $fake->assertSentCount(1);
    }

    #[DataProvider('securityOverrides')]
    public function testRequestSecurityOverridesConnectorCredentials(array $security, bool $authenticated): void
    {
        [$class] = $this->generate(['security' => $security]);
        $fake = new MockClient([new MockResponse('1', 200, ['Content-Type' => 'application/json'])]);
        $response = $this->manager()->send(new RequestGeneratorConnector, new $class, $fake);
        $this->assertSame($authenticated, $response->toPsrRequest()->hasHeader('Authorization'));
    }

    /**
     * Distinguish public operations from optional authentication.
     */
    public static function securityOverrides(): iterable
    {
        yield 'public' => [[], false];
        yield 'optional' => [[(object) [], ['token' => []]], true];
    }

    public function testRequiredAuthenticationFailsBeforeSending(): void
    {
        [$class] = $this->generate([]);
        $this->expectException(MissingAuthenticatorException::class);
        $this->manager()->send(new RequestGeneratorConnector(null), new $class, new MockClient);
    }

    public function testStreamingVariantKeepsTheOrdinaryOperationAndHidesItsFixedInput(): void
    {
        [$ordinary, $streaming] = $this->generate([
            'parameters' => [['name' => 'watch', 'in' => 'query', 'schema' => ['type' => 'boolean']]],
            'responses' => ['200' => ['description' => 'Values', 'content' => [
                'application/json' => ['schema' => ['type' => 'integer']],
                'application/json;stream=watch' => ['schema' => ['type' => 'integer']],
            ]]],
        ], static fn (SdkDefinition $definition) => $definition->variant('send', OperationVariant::make('Watch')
            ->fixedParameter('watch', true)->accept('application/json;stream=watch')->response(ResponseMapping::make()->jsonLines())->streaming()));
        $this->assertSame([], (new $ordinary)->options());
        $request = new $streaming;
        $this->assertSame(['stream' => true], $request->options());
        $this->assertFalse($request->cachingEnabled());
        $this->assertSame('/items?watch=true', $request->resolveEndpoint());
        $fake = new MockClient([new MockResponse("1\n2\n", 200, ['Content-Type' => 'application/json;stream=watch'])]);
        $response = $this->manager()->send(new RequestGeneratorConnector, $request, $fake);
        $this->assertInstanceOf(Generator::class, $response->dto());
        $this->assertSame([1, 2], iterator_to_array($response->dto()));
    }

    public function testParameterPoliciesControlSignaturesAndWireValuesAcrossVariants(): void
    {
        [$ordinary, $inherited, $replacement] = $this->generate([
            'parameters' => [
                ['name' => 'watch', 'in' => 'query', 'schema' => ['type' => 'boolean']],
                ['name' => 'unused', 'in' => 'query', 'schema' => ['type' => 'string']],
                ['name' => 'manager', 'in' => 'query', 'schema' => ['type' => 'string']],
            ],
        ], static fn (SdkDefinition $definition) => $definition
            ->parameters('send', ParameterMapping::make()->fixed('watch', false)->exclude('unused')->required('manager'))
            ->variant('send', OperationVariant::make('Inherited'))
            ->variant('send', OperationVariant::make('Replacement')->parameters(ParameterMapping::make()->fixed('watch', true))));

        foreach ([$ordinary, $inherited] as $class) {
            $parameters = (new ReflectionMethod($class, '__construct'))->getParameters();
            $this->assertSame(['manager'], array_map(static fn ($parameter) => $parameter->getName(), $parameters));
            $this->assertFalse($parameters[0]->isOptional());
            $this->assertSame('/items?watch=false&manager=platform', (new $class('platform'))->resolveEndpoint());
        }

        $parameters = (new ReflectionMethod($replacement, '__construct'))->getParameters();
        $this->assertSame(['unused', 'manager'], array_map(static fn ($parameter) => $parameter->getName(), $parameters));
        $this->assertTrue($parameters[1]->isOptional());
        $this->assertSame('/items?watch=true', (new $replacement)->resolveEndpoint());
        $this->assertSame('/items?watch=true&unused=restored&manager=', (new $replacement(unused: 'restored', manager: ''))->resolveEndpoint());
    }

    public function testVendorVariantUsesItsSelectedSchemaWithTheConfiguredResponseContentType(): void
    {
        [$ordinary, $variant] = $this->generate([
            'responses' => ['200' => ['description' => 'Values', 'content' => [
                'application/json' => ['schema' => ['type' => 'integer']],
                'application/vnd.example.values+json' => ['schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
            ]]],
        ], static fn (SdkDefinition $definition) => $definition
            ->response('send', ResponseMapping::make()->servedAs('application/json'))
            ->variant('send', OperationVariant::make('Values')->accept('application/vnd.example.values+json')));
        $manager = $this->manager();
        $connector = new RequestGeneratorConnector;
        $fake = new MockClient([
            new MockResponse('7', 200, ['Content-Type' => 'application/json']),
            new MockResponse('[1,2]', 200, ['Content-Type' => 'application/json; charset=utf-8']),
            new MockResponse('[1,2]', 200, ['Content-Type' => 'application/vnd.example.values+json']),
        ]);
        $response = $manager->send($connector, new $ordinary, $fake);
        $this->assertSame('application/json', $response->toPsrRequest()->getHeaderLine('Accept'));
        $this->assertSame(7, $response->dtoOrFail());
        $response = $manager->send($connector, new $variant, $fake);
        $this->assertSame('application/vnd.example.values+json', $response->toPsrRequest()->getHeaderLine('Accept'));
        $this->assertSame([1, 2], $response->dtoOrFail());

        $this->expectException(substr($variant, 0, strrpos($variant, '\\')) . '\Exceptions\HydrationException');
        $this->expectExceptionMessage('Unexpected response media');
        $manager->send($connector, new $variant, $fake)->dtoOrFail();
    }

    #[DataProvider('servedMedia')]
    public function testMultipleServedTypesKeepAcceptAndStreamBytes(array $declarations, array $types, array $accepted, string $rejected): void
    {
        [$class] = $this->generate([
            'responses' => ['200' => ['description' => 'Raw data', 'content' => array_fill_keys($declarations, (object) [])]],
        ], static fn (SdkDefinition $definition) => $definition
            ->response('send', ResponseMapping::make()->media($declarations[0])->servedAs(...$types)->stream()));
        $manager = $this->manager();
        $connector = new RequestGeneratorConnector;

        foreach ($accepted as $type) {
            $response = $manager->send($connector, new $class, new MockClient([
                new MockResponse("raw\x00bytes", 200, ['Content-Type' => $type]),
            ]));

            $this->assertSame($declarations[0], $response->toPsrRequest()->getHeaderLine('Accept'));
            $this->assertSame("raw\x00bytes", (string) $response->dtoOrFail());
        }

        $this->expectException(substr($class, 0, strrpos($class, '\\')) . '\Exceptions\HydrationException');
        $this->expectExceptionMessage('Unexpected response media');
        $manager->send($connector, new $class, new MockClient([
            new MockResponse('raw', 200, ['Content-Type' => $rejected]),
        ]))->dtoOrFail();
    }

    /**
     * Exercise simple alternatives, parameter matching and excluded representations.
     */
    public static function servedMedia(): iterable
    {
        yield 'base types' => [
            ['application/vnd.example.raw+json'], ['text/plain', 'application/octet-stream'],
            ['text/plain; charset=utf-8', 'application/octet-stream'], 'application/vnd.example.raw+json',
        ];
        yield 'parameterized alternative' => [
            ['application/vnd.example.raw+json'], ['application/octet-stream', 'text/plain;charset=utf-8'],
            ['application/octet-stream', 'text/plain;charset=UTF-8'], 'text/plain;charset=iso-8859-1',
        ];
        yield 'excluded representation' => [
            ['application/json', 'application/json;stream=watch'], ['application/json', 'text/plain'],
            ['application/json;charset=utf-8', 'text/plain'], 'application/json;stream=watch',
        ];
    }

    /**
     * Create the framework manager without booting an application or making network calls.
     */
    private function manager(): SaloonManager
    {
        $http = new Factory;
        $http->registerConnection('saloon');
        $config = Double::for(ConfigRepository::class)->strict();
        $config->allows('string')->with('saloon.connection.name')->returns('saloon');

        return new SaloonManager(new Sender($http, $config), Double::for(CacheFactory::class)->strict(), Double::for(RateLimiter::class, override: true)->strict()->instance(), $config, new Dispatcher);
    }

    /**
     * Render requests with simple values so the test focuses on artifact integration.
     */
    private function generate(array $operation, ?Closure $configure = null): array
    {
        $namespace = __NAMESPACE__ . '\Requests' . hash('xxh128', $this->nameWithDataSet());
        $layout = $this->packageLayout($namespace);
        $operation += ['operationId' => 'send', 'responses' => ['200' => ['description' => 'Value', 'content' => [
            'application/json' => ['schema' => ['type' => 'integer']],
        ]]]];
        $path = array_any($operation['parameters'] ?? [], static fn (array $parameter): bool => $parameter['in'] === 'path') ? '/items/{id}' : '/items';
        $this->writeDocument('api.json', [
            'openapi' => '3.1.2', 'info' => ['title' => 'Requests', 'version' => '1'],
            'security' => [['token' => []]],
            'components' => ['securitySchemes' => ['token' => ['type' => 'http', 'scheme' => 'bearer']]],
            'paths' => [$path => ['post' => $operation]],
        ]);
        $builder = SdkDefinition::make('api.json', $namespace);
        $configure?->__invoke($builder);
        $definition = $builder->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $requests = new RequestGenerator($context);
        $artifacts = [];
        $result = [];

        foreach ($model->sources['default']->operations as $operation) {
            $name = $operation->variant ?? $names->operation($operation->source);
            $result[] = $namespace . '\\' . $name;
            $artifacts[] = $requests->generate($operation, $namespace . '\\' . $name, $name . '.php');
        }

        $source = $model->sources['default']->entry->node;
        $parameters = (new ParameterGenerator)->generate($namespace, $source, ...$requests->parameterHelpers());

        if ($parameters !== null) {
            $artifacts[] = $parameters;
        }

        array_push($artifacts, ...(new WireGenerator)->generate($namespace, $source, ...$requests->helpers()));
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        foreach ($artifacts as $artifact) {
            $file = $this->tempDir . '/' . $artifact->path();
            $this->files->ensureDirectoryExists(dirname($file));
            $this->files->put($file, $renderer->render($artifact));
            require $file;
        }

        return $result;
    }
}

class RequestGeneratorConnector extends Connector
{
    /**
     * Supply runtime credentials independently of generated request values.
     */
    public function __construct(private ?Authenticator $credentials = new TokenAuthenticator('tenant-key'))
    {
    }

    /**
     * Keep an initial query while generated requests supply their own encoded pairs.
     */
    public function resolveBaseUrl(): string
    {
        return 'https://api.test/base?existing=yes';
    }

    /**
     * Return the connector's caller-owned credentials.
     */
    protected function defaultAuth(): ?Authenticator
    {
        return $this->credentials;
    }
}
