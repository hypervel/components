<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Rendering;

use Closure;
use GuzzleHttp\Cookie\SetCookie;
use GuzzleHttp\Psr7\Uri;
use Hypervel\Data\Optional;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\UrlResolver;
use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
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
use Hypervel\SdkGenerator\Rendering\ParameterRenderer;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\SdkGenerator\Rendering\ValueRenderer;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use Nette\PhpGenerator\Parameter;
use Nette\PhpGenerator\PhpNamespace;
use PhpParser\ParserFactory;
use ReflectionMethod;

use function array_push;
use function array_values;
use function basename;
use function hash;
use function usort;

class ParameterRendererTest extends TestCase
{
    use VerifiesDoubles;

    public function testConstructorsAndEndpointsPreserveAbsenceFalsyValuesAndEncodedQueries(): void
    {
        [$class] = $this->generate([
            ['name' => 'enabled', 'in' => 'query', 'schema' => ['type' => 'boolean']],
            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
            ['name' => 'note', 'in' => 'query', 'schema' => ['type' => ['string', 'null']]],
        ]);
        $constructor = new ReflectionMethod($class, '__construct');
        $this->assertSame('id', $constructor->getParameters()[0]->getName());
        $this->assertInstanceOf(Optional::class, $constructor->getParameters()[1]->getDefaultValue());
        $this->assertSame('/items/a%2Fb', (new $class(id: 'a/b'))->resolveEndpoint());
        $endpoint = (new $class(id: 'a/b', enabled: false, tags: ['a b', '0'], note: null))->resolveEndpoint();
        $this->assertSame('/items/a%2Fb?enabled=false&tags=a%20b&tags=0&note=', $endpoint);
        $this->assertSame(
            'https://api.test/v1/items/a%2Fb?base=1&enabled=false&tags=a%20b&tags=0&note=',
            (string) UrlResolver::resolve('https://api.test/v1?base=1', $endpoint, false)
        );
        $this->assertSame('/items/0', (new $class(id: '0', tags: []))->resolveEndpoint());
    }

    public function testHeadersAndCookiesAreAppliedWithoutOmittingEmptyStrings(): void
    {
        [$class] = $this->generate([
            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'X-Client', 'in' => 'header', 'schema' => ['type' => 'string']],
            ['name' => 'preference', 'in' => 'cookie', 'schema' => ['type' => ['string', 'null']]],
        ]);
        $request = new $class(id: 'id', xClient: 'a b/c', preference: null);
        $this->assertSame(['X-Client' => 'a b/c'], $request->headers());
        $pending = Double::for(PendingRequest::class)->strict();
        $pending->expects('uri')->returns(new Uri('https://tenant.test/items/id'));
        $pending->expects('withCookie')->with(Argument::satisfies(static fn (SetCookie $cookie): bool => $cookie->getName() === 'preference'
            && $cookie->getValue() === '' && $cookie->getDomain() === 'tenant.test'));
        $request->boot($pending);

        $this->assertSame([], (new $class(id: 'id'))->headers());
        (new $class(id: 'id'))->boot(Double::for(PendingRequest::class)->strict());
    }

    public function testContentCodecsAndStructuredStylesUseTheWireRepresentation(): void
    {
        [$class] = $this->generate([
            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'filter', 'in' => 'query', 'style' => 'deepObject', 'explode' => true,
                'schema' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]],
            ['name' => 'payload', 'in' => 'query', 'content' => ['application/json' => ['schema' => true]]],
            ['name' => 'count', 'in' => 'header', 'content' => ['text/plain' => ['schema' => ['type' => 'integer']]]],
        ]);
        $request = new $class(id: 'id', filter: ['name' => 'a/b'], payload: (object) [], count: 0);

        $this->assertSame('/items/id?filter%5Bname%5D=a%2Fb&payload=%7B%7D', $request->resolveEndpoint());
        $this->assertSame(['count' => '0'], $request->headers());
    }

    public function testFixedVariantValuesBypassDateConversionAndConstructorArguments(): void
    {
        [$ordinary, $variant] = $this->generate([
            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'date', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date']],
        ], static fn (SdkDefinition $definition) => $definition
            ->types(static fn (TypeMapping $types) => $types->dateFormat('m/d/Y'))
            ->variant('getItems', OperationVariant::make('PinnedRequest')->fixedParameter('date', '2026-01-02')));

        $this->assertCount(2, (new ReflectionMethod($ordinary, '__construct'))->getParameters());
        $this->assertCount(1, (new ReflectionMethod($variant, '__construct'))->getParameters());
        $this->assertSame('/items/id?date=2026-01-02', (new $variant(id: 'id'))->resolveEndpoint());
    }

    public function testContentQueriesRetainRequiredEmptyValuesAndOptionalAbsence(): void
    {
        [$class] = $this->generate([
            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'term', 'in' => 'query', 'required' => true, 'content' => ['text/plain' => ['schema' => ['type' => 'string']]]],
            ['name' => 'payload', 'in' => 'query', 'content' => ['application/json' => ['schema' => true]]],
        ]);

        $this->assertSame('/items/id?term=', (new $class(id: 'id', term: ''))->resolveEndpoint());
        $this->assertSame('/items/id?term=&payload=null', (new $class(id: 'id', term: '', payload: null))->resolveEndpoint());
    }

    public function testInlineEnumAnnotationsRemainOnTheParameter(): void
    {
        [$class] = $this->generate([
            ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
            ['name' => 'state', 'in' => 'query', 'description' => 'Filter the results.', 'schema' => [
                'type' => 'string', 'enum' => ['ready'], 'description' => 'Use only with a label.', 'deprecated' => true,
            ]],
        ]);
        $comment = (new ReflectionMethod($class, '__construct'))->getDocComment();

        $this->assertStringContainsString('$state Deprecated. Filter the results.', $comment);
        $this->assertStringContainsString('Use only with a label.', $comment);
    }

    /**
     * Assemble a real Saloon request from compiled parameter and conversion renderers.
     *
     * @return list<class-string<Request>>
     */
    private function generate(array $parameters, ?Closure $configure = null): array
    {
        $namespace = __NAMESPACE__ . '\Generated' . hash('xxh128', $this->nameWithDataSet());
        $layout = $this->packageLayout($namespace);
        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'Parameters', 'version' => '1'],
            'paths' => ['/items/{id}' => ['get' => ['operationId' => 'getItems', 'parameters' => $parameters,
                'responses' => ['204' => ['description' => 'No content']],
            ]]],
        ]);
        $builder = SdkDefinition::make('api.json', $namespace);
        $configure?->__invoke($builder);
        $definition = $builder->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());
        $artifacts = [];
        $helpers = [];
        $wire = [];
        $result = [];

        foreach ($model->sources['default']->operations as $operation) {
            $name = $operation->variant ?? 'ExampleRequest';
            $scope = new PhpNamespace($namespace);
            $class = $scope->addClass($name)->setExtends(Request::class);
            $class->addProperty('method', Method::GET)->setProtected()->setType(Method::class);
            $values = new ValueRenderer($context, $scope, $class);
            $parameters = new ParameterRenderer($context, $scope, $values, $operation);
            $constructor = $class->addMethod('__construct');
            $parameters->addParameters($constructor);
            $arguments = array_values($constructor->getParameters());
            usort($arguments, static fn (Parameter $left, Parameter $right): int => $left->hasDefaultValue() <=> $right->hasDefaultValue());
            $constructor->setParameters($arguments);
            $class->addMethod('resolveEndpoint')->setReturnType('string')->setBody($parameters->endpoint());
            $class->addMethod('defaultHeaders')->setProtected()->setReturnType('array')->setBody("\$headers = [];\n" . $parameters->headers() . "\nreturn \$headers;");
            $boot = $class->addMethod('boot')->setReturnType('void')->setBody($parameters->cookies());
            $boot->addParameter('pendingRequest')->setType(PendingRequest::class);
            $artifacts[] = new GeneratedType(
                ArtifactKind::Request,
                $namespace . '\\' . $name,
                $name . '.php',
                $scope,
                $class,
                $operation->source->rawSource->node,
                methodOverrides: ['resolveEndpoint', 'defaultHeaders', 'boot'],
                propertyOverrides: ['method']
            );
            array_push($helpers, ...$parameters->helpers());
            array_push($wire, ...$values->helpers());
            $result[] = $namespace . '\\' . $name;
        }

        $helper = (new ParameterGenerator)->generate($namespace, $model->sources['default']->entry->node, ...$helpers);
        if ($helper !== null) {
            $artifacts[] = $helper;
        }
        array_push($artifacts, ...(new WireGenerator)->generate($namespace, $model->sources['default']->entry->node, ...$wire));

        foreach ($artifacts as $artifact) {
            $path = $this->tempDir . '/' . basename($artifact->path());
            $this->files->put($path, $renderer->render($artifact));
            require $path;
        }

        return $result;
    }
}
