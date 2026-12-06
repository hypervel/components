<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\Artifacts\ParameterGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\RequestGenerator;
use Hypervel\SdkGenerator\Generation\Artifacts\ResourceGenerator;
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
use JMac\Testing\Matching\Argument;
use PhpParser\ParserFactory;
use ReflectionMethod;
use SensitiveParameter;

use function array_map;
use function dirname;
use function hash;
use function preg_match_all;

class ResourceGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    public function testResourcesForwardTypedInputsAndKeepChildWrappersFresh(): void
    {
        $context = $this->context();
        $namespace = $context->model->definition->package->namespace;
        $operation = $context->model->sources['default']->operations[0];
        $source = $operation->source->rawSource->node;
        $requests = new RequestGenerator($context);
        $request = $requests->generate($operation, $namespace . '\Requests\Update', 'Requests/Update.php');
        $resources = new ResourceGenerator($context);
        $child = $resources->generate($namespace . '\Resources\ItemsResource', 'Resources/ItemsResource.php', $source, [
            'update' => ['operation' => $operation, 'className' => $request->className()],
        ]);
        $root = $resources->generate($namespace . '\Resources\RootResource', 'Resources/RootResource.php', $source, [], ['items' => $child]);
        $artifacts = [$request, $child, $root, (new ParameterGenerator)->generate($namespace, $source, ...$requests->parameterHelpers()),
            ...(new WireGenerator)->generate($namespace, $source, ...$requests->helpers())];
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());

        foreach ($artifacts as $artifact) {
            $file = $this->tempDir . '/' . $artifact->path();
            $this->files->ensureDirectoryExists(dirname($file));
            $this->files->put($file, $renderer->render($artifact));
            require $file;
        }

        $response = Double::for(Response::class)->strict();
        $connector = Double::for(Connector::class)->strict();
        $connector->expects('send')->with(Argument::satisfies(
            static fn (Request $sent): bool => $sent->resolveEndpoint() === '/groups/group%2Fone/items/one%2Ftwo'
            && (string) $sent->copyBodyRepository() === '[1,2]'
        ))->returns($response);
        $rootClass = $root->className();
        $resource = new $rootClass($connector);
        $this->assertNotSame($resource->items(), $resource->items());
        $this->assertSame($response, $resource->items()->update('group/one', 'one/two', [1, 2]));

        $method = new ReflectionMethod($child->className(), 'update');
        $this->assertSame(['groupId', 'id', 'body', 'secret'], array_map(static fn ($parameter) => $parameter->getName(), $method->getParameters()));
        $this->assertSame(['groupId', 'id', 'body', 'secret'], array_map(static fn ($parameter) => $parameter->getName(), (new ReflectionMethod($request->className(), '__construct'))->getParameters()));
        $this->assertInstanceOf(Optional::class, $method->getParameters()[3]->getDefaultValue());
        $this->assertCount(1, $method->getParameters()[3]->getAttributes(SensitiveParameter::class));
        $this->assertStringContainsString('@return Response<int>', $method->getDocComment());
        $this->assertStringContainsString('@param list<int> $body', $method->getDocComment());
        preg_match_all('/@param[^\n]*\$(\w+)/', $method->getDocComment(), $documented);
        $this->assertSame(['groupId', 'id', 'body', 'secret'], $documented[1]);
    }

    public function testOperationAndChildMethodsCannotOverwriteEachOther(): void
    {
        $context = $this->context();
        $namespace = $context->model->definition->package->namespace;
        $operation = $context->model->sources['default']->operations[0];
        $source = $operation->source->rawSource->node;
        $generator = new ResourceGenerator($context);
        $child = $generator->generate($namespace . '\Resources\ChildResource', 'Resources/ChildResource.php', $source, []);

        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('collides');
        $generator->generate($namespace . '\Resources\RootResource', 'Resources/RootResource.php', $source, [
            'update' => ['operation' => $operation, 'className' => $namespace . '\Requests\Update'],
        ], ['UPDATE' => $child]);
    }

    /**
     * Compile one operation with shared request and resource signature requirements.
     */
    private function context(): GenerationContext
    {
        $namespace = __NAMESPACE__ . '\Resources' . hash('xxh128', $this->nameWithDataSet());
        $layout = $this->packageLayout($namespace);
        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'Resources', 'version' => '1'],
            'paths' => ['/groups/{group_id}/items/{id}' => ['parameters' => [
                ['name' => 'group_id', 'in' => 'path', 'required' => true, 'description' => 'The owning group.', 'schema' => ['type' => 'string']],
            ], 'post' => [
                'operationId' => 'update', 'parameters' => [
                    ['name' => 'secret', 'in' => 'query', 'description' => 'The access credential.', 'schema' => ['type' => 'string', 'format' => 'password']],
                    ['name' => 'id', 'in' => 'path', 'required' => true, 'description' => 'The item to update.', 'schema' => ['type' => 'string']],
                ],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => ['type' => 'integer']]]]],
                'responses' => ['200' => ['description' => 'Updated', 'content' => ['application/json' => ['schema' => ['type' => 'integer']]]]],
            ]]],
        ]);
        $definition = SdkDefinition::make('api.json', $namespace)->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);

        return new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
    }
}
