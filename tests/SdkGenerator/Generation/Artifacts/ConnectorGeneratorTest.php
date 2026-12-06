<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use Closure;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Auth\TokenAuthenticator;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Pagination\Contracts\HasRequestPagination;
use Hypervel\Saloon\Pagination\Paginator;
use Hypervel\SdkGenerator\Definition\ConnectorConfiguration;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Generation\Artifacts\ConnectorGenerator;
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
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

use function array_map;
use function array_replace;
use function hash;

class ConnectorGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    #[DataProvider('security')]
    public function testConstructorAuthenticationFollowsAllSelectedOperations(array $security, ?array $second, ?bool $required): void
    {
        $class = $this->generate($security, $second);
        $parameters = (new ReflectionMethod($class, '__construct'))->getParameters();
        $names = array_map(static fn ($parameter) => $parameter->getName(), $parameters);

        if ($required === null) {
            $this->assertSame(['baseUrl'], $names);
            $this->assertNull((new $class)->authenticator());
        } else {
            $this->assertSame($required ? ['authenticator', 'baseUrl'] : ['baseUrl', 'authenticator'], $names);
            $auth = $parameters[$required ? 0 : 1];
            $this->assertSame(! $required, $auth->allowsNull());
            $first = new TokenAuthenticator('tenant-one');
            $second = new TokenAuthenticator('tenant-two');
            $one = new $class(authenticator: $first);
            $two = new $class(authenticator: $second, baseUrl: 'https://second.test');
            $this->assertSame($first, $one->authenticator());
            $this->assertSame($second, $two->authenticator());
            $this->assertSame('https://provider.test/v1', $one->resolveBaseUrl());
            $this->assertSame('https://second.test', $two->resolveBaseUrl());
        }
    }

    /**
     * Cover required, optional, public and mixed operation sets.
     */
    public static function security(): iterable
    {
        yield 'required' => [[['token' => []]], null, true];
        yield 'public' => [[], null, null];
        yield 'optional' => [[(object) [], ['token' => []]], null, false];
        yield 'mixed' => [[['token' => []]], [], false];
    }

    public function testRuntimeUrlAndNamedConnectionDefaults(): void
    {
        $class = $this->generate([], configure: static fn (SdkDefinition $definition) => $definition->connector('ServiceConnector', static fn (ConnectorConfiguration $connector) => $connector
            ->withoutDefaultBaseUrl()->connection('cloud')->header('User-Agent', 'example-sdk')
            ->query('region', 'eu')->query('123', 'default')->option('timeout', 4)->allowBaseUrlOverride()));
        $this->assertFalse((new ReflectionMethod($class, '__construct'))->getParameters()[0]->isDefaultValueAvailable());
        $connector = new $class('https://tenant.test');
        $this->assertSame('https://tenant.test', $connector->resolveBaseUrl());
        $this->assertSame('cloud', $connector->resolveHttpConnection());
        $this->assertSame(['User-Agent' => 'example-sdk'], $connector->headers());
        $this->assertSame(['region' => 'eu', 123 => 'default'], $connector->queryParameters());
        $this->assertSame(['timeout' => 4], $connector->options());
        $this->assertTrue($connector->allowsBaseUrlOverride());

        $request = new class extends Request {
            protected Method $method = Method::GET;

            public function resolveEndpoint(): string
            {
                return '/items?123=a%2fb&123=c';
            }
        };
        $pending = new PendingRequest($connector, $request);
        $this->assertSame('123=a%2fb&123=c&region=eu', $pending->finalizeUri()->uri()->getQuery());
        $this->assertSame('region=eu&123=override', $pending->withQueryParameters([123 => 'override'])->finalizeUri()->uri()->getQuery());
    }

    public function testPaginationDelegatesToTheRequestAndRejectsNonPaginatedRequests(): void
    {
        $class = $this->generate([], configure: static fn (SdkDefinition $definition) => $definition->pagination('listItems', Pagination::page('page', perPageParameter: null, items: [])));
        $connector = new $class;
        $paginator = Double::for(Paginator::class)->strict();
        $request = Double::for(PaginatableConnectorRequest::class)->strict();
        $request->expects('paginate')->with(Argument::same($connector))->returns($paginator);
        $this->assertSame($paginator, $connector->paginate($request));

        $this->expectException(InvalidArgumentException::class);
        $connector->paginate(Double::for(Request::class)->strict());
    }

    /**
     * Compile connector policy against selected operations without bootstrapping an app.
     *
     * @return class-string<Connector>
     */
    private function generate(array $security, ?array $second = null, ?Closure $configure = null): string
    {
        $namespace = __NAMESPACE__ . '\Connectors' . hash('xxh128', $this->nameWithDataSet());
        $layout = $this->packageLayout($namespace);
        $operation = ['operationId' => 'listItems', 'security' => $security,
            'parameters' => [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            'responses' => ['200' => ['description' => 'Items', 'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => ['type' => 'string']]]]]],
        ];
        $paths = ['/items' => ['get' => $operation]];

        if ($second !== null) {
            $paths['/other'] = ['get' => array_replace($operation, ['operationId' => 'other', 'security' => $second])];
        }

        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'Connector', 'version' => '1'],
            'servers' => [['url' => 'https://provider.test/v1']],
            'components' => ['securitySchemes' => ['token' => ['type' => 'http', 'scheme' => 'bearer']]],
            'paths' => $paths,
        ]);
        $builder = SdkDefinition::make('api.json', $namespace);
        $configure?->__invoke($builder);
        $definition = $builder->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $artifact = (new ConnectorGenerator($context))->generate([]);
        $file = $this->tempDir . '/Connector.php';
        $this->files->put($file, (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact));
        require $file;

        return $artifact->className();
    }
}

abstract class PaginatableConnectorRequest extends Request implements HasRequestPagination
{
}
