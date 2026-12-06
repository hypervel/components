<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\SaloonManager;
use Hypervel\SdkGenerator\Definition\Grouping;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\ResourcePath;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactGenerator;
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

use function array_filter;
use function array_keys;
use function array_reverse;
use function dirname;
use function hash;
use function json_decode;
use function str_ends_with;
use function str_starts_with;

class ArtifactGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    public function testHierarchicalResourcesAndVariantsShareOneConcreteConnector(): void
    {
        $context = $this->context(static fn (SdkDefinition $definition) => $definition
            ->grouping(static fn (Grouping $grouping) => $grouping->resolveUsing(static fn () => ResourcePath::make('Apps', 'V1', 'Items')))
            ->variant('listItems', OperationVariant::make('PinnedItems')->fixedParameter('limit', 10)));
        $code = $this->render($context);
        $this->assertArrayHasKey('Resources/Apps/V1/ItemsResource.php', $code);
        $this->assertArrayHasKey('Requests/Apps/V1/Items/PinnedItems.php', $code);
        $connector = $this->load($context, $code);
        $response = Double::for(Response::class)->strict();
        $manager = Double::for(SaloonManager::class)->strict();
        $manager->expects('send')->with(Argument::same($connector), Argument::satisfies(
            static fn (Request $request): bool => str_ends_with($request::class, '\PinnedItems') && $request->resolveEndpoint() === '/items?limit=10'
        ), null)->returns($response);
        Container::getInstance()->instance('saloon', $manager);

        $this->assertSame($response, $connector->apps()->v1()->items()->pinnedItems());
        $this->assertNotSame($connector->apps(), $connector->apps());
    }

    public function testAllTagsExposeTheSameRequestWithoutDuplicatingItsArtifact(): void
    {
        $context = $this->context(static fn (SdkDefinition $definition) => $definition->grouping(static fn (Grouping $grouping) => $grouping->allTags()));
        $code = $this->render($context);
        $this->assertCount(1, array_filter(array_keys($code), static fn (string $path): bool => str_starts_with($path, 'Requests/')));
        $connector = $this->load($context, $code);
        $classes = [];
        $manager = Double::for(SaloonManager::class)->strict();
        $manager->expects('send')->times(2)->with(Argument::same($connector), Argument::type(Request::class), null)->resolves(static function (Connector $connector, Request $request) use (&$classes): Response {
            $classes[] = $request::class;

            return Double::for(Response::class)->strict();
        });
        Container::getInstance()->instance('saloon', $manager);
        $connector->items()->listItems();
        $connector->search()->listItems();
        $this->assertSame($classes[0], $classes[1]);
    }

    public function testSourceNamespaceSeparatesModelsRequestsAndResources(): void
    {
        $context = $this->context(function (SdkDefinition $definition): void {
            $document = json_decode($this->files->get($this->tempDir . '/api.json'), true, flags: JSON_THROW_ON_ERROR);
            $response = ['description' => 'Items', 'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Item']]]]];

            foreach (['api' => 'integer', 'billing' => 'string'] as $source => $type) {
                $document['paths']['/items']['get']['operationId'] = $source . 'Item';
                $document['paths']['/items']['get']['tags'] = [$source];
                $document['paths']['/items']['get']['responses'] = ['200' => $response];
                $document['components']['schemas']['Item'] = ['type' => 'object', 'properties' => ['id' => ['type' => $type]], 'required' => ['id']];
                $this->writeDocument($source . '.json', $document);
            }

            $definition->source(OpenApiSource::file('billing.json')->key('billing')->namespace('Billing'))
                ->pagination('billingItem', Pagination::page('limit', perPageParameter: null), source: 'billing');
        });

        $code = $this->render($context);
        $this->assertArrayHasKey('Data/ItemData.php', $code);
        $this->assertArrayHasKey('Billing/Data/ItemData.php', $code);
        $this->assertArrayHasKey('Billing/Resources/BillingResource.php', $code);
        $this->assertArrayHasKey('Billing/Requests/Billing/BillingItem.php', $code);
        $this->assertArrayHasKey('Billing/Pagination/Billing/BillingItemPaginator.php', $code);
        $this->assertStringContainsString('Billing\Data\ItemData', $code['Billing/Requests/Billing/BillingItem.php']);
        $this->assertStringContainsString('Billing\Pagination\Billing\BillingItemPaginator', $code['Billing/Requests/Billing/BillingItem.php']);
    }

    public function testGenerationIsStableAcrossReorderedPathsAndSourceMembers(): void
    {
        $first = $this->context();
        $second = $this->context(reverse: true);

        $this->assertSame($this->render($first), $this->render($second));
    }

    public function testResourceOverridesAndInheritedConnectorCollisionsAreChecked(): void
    {
        $context = $this->context(static fn (SdkDefinition $definition) => $definition->naming(static fn (Naming $naming) => $naming->resource('Items', 'SendResource')));
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('collides');
        $this->render($context);
    }

    /**
     * Assemble a compact multi-tag description through the public source compiler.
     */
    private function context(?Closure $configure = null, bool $reverse = false): GenerationContext
    {
        $namespace = __NAMESPACE__ . '\Assembled' . hash('xxh128', $this->nameWithDataSet());
        $layout = $this->packageLayout($namespace);
        $paths = ['/items' => ['get' => [
            'operationId' => 'listItems', 'tags' => ['Items', 'Search'],
            'parameters' => [['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']]],
            'responses' => ['204' => ['description' => 'No content']],
        ]]];

        if ($configure === null) {
            $paths['/status'] = ['get' => ['operationId' => 'status', 'responses' => ['204' => ['description' => 'Ready']]]];
        }

        $document = ['openapi' => '3.1.0', 'info' => ['title' => 'Assembly', 'version' => '1'],
            'servers' => [['url' => 'https://provider.test']], 'paths' => $reverse ? array_reverse($paths, true) : $paths];
        $this->writeDocument('api.json', $reverse ? array_reverse($document, true) : $document);
        $builder = SdkDefinition::make('api.json', $namespace);
        $configure?->__invoke($builder);
        $definition = $builder->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);

        return new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
    }

    /**
     * Render and validate the complete artifact set before loading any PHP.
     *
     * @return array<string, string>
     */
    private function render(GenerationContext $context): array
    {
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());
        $code = [];

        foreach ((new ArtifactGenerator)->generate($context) as $artifact) {
            $code[$artifact->path()] = $renderer->render($artifact, $context->model->definition->customizers);
        }

        return $code;
    }

    /**
     * Load generated files from this test's scratch directory.
     *
     * @param array<string, string> $code
     */
    private function load(GenerationContext $context, array $code): Connector
    {
        foreach ($code as $path => $source) {
            $file = $this->tempDir . '/generated/' . $path;
            $this->files->ensureDirectoryExists(dirname($file));
            $this->files->put($file, $source);
            require $file;
        }

        $class = $context->model->definition->package->namespace . '\\' . $context->model->definition->connector->name;

        return new $class;
    }
}
