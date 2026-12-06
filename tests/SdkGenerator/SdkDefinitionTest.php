<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator;

use Hypervel\SdkGenerator\Definition\Authentication;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\ConnectorConfiguration;
use Hypervel\SdkGenerator\Definition\Grouping;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\OperationSelection;
use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\ParameterMapping;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\ResponseMode;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\SdkDefinition;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_key_first;
use function array_keys;
use function array_map;
use function json_encode;

class SdkDefinitionTest extends TestCase
{
    /**
     * Create component metadata and deliberately undecodable provider input.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files->put($this->tempDir . '/sdk.php', '<?php');
        $this->files->put($this->tempDir . '/api.json', 'not parsed while freezing');
        $this->files->put($this->tempDir . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['Example\Sdk\\' => ['src/', 'generated/']]],
            'require' => ['php' => '^8.4', 'hypervel/data' => '^0.4', 'hypervel/saloon' => '^0.4', 'hypervel/support' => '^0.4'],
        ], JSON_THROW_ON_ERROR));
    }

    public function testMinimalDefinitionFreezesWithoutLoadingProviderContent(): void
    {
        $configuration = SdkDefinition::make('api.json', 'Example\Sdk')->freeze($this->tempDir . '/sdk.php', $this->files);

        $this->assertSame('SdkConnector', $configuration->connector->name);
        $this->assertSame('default', $configuration->primarySource);
        $this->assertSame(['default'], array_keys($configuration->sources));
        $this->assertSame($this->tempDir . '/api.json', $configuration->sources['default']->entry->file);
        $this->assertSame($this->tempDir . '/generated', $configuration->package->output);
        $this->assertNull($configuration->defaultResponse);
        $this->assertSame([], $configuration->variants);
        $this->assertSame([], $configuration->parameters);
        $this->assertSame([], $configuration->customizers);
        $this->assertDirectoryDoesNotExist($configuration->package->output);
    }

    public function testAllBuildersFreezeIntoIndependentGenerationConfiguration(): void
    {
        $source = OpenApiSource::file('api.json')->key('current')->revision('snapshot');
        $response = ResponseMapping::make()->path('items')->bigIntegersAsStrings();
        $pagination = Pagination::page(items: 'items');
        $parameters = ParameterMapping::make()->exclude('watch');
        $customizer = static function (GeneratedType $type): void {
            throw new LogicException('Customizers run after rendering, not freezing.');
        };
        $definition = SdkDefinition::make($source, 'Example\Sdk')
            ->source(OpenApiSource::file('api.json')->key('legacy')->namespace('Legacy'))
            ->connector('ServiceConnector', static fn (ConnectorConfiguration $connector) => $connector->connection('service')->header('X-Client', 'sdk'))
            ->operations(static fn (OperationSelection $operations) => $operations->includeTags('Items')->where(static fn () => throw new LogicException('Selection has not started.')))
            ->grouping(static fn (Grouping $grouping) => $grouping->allTags())
            ->naming(static fn (Naming $naming) => $naming->operation('listItems', 'ListAvailableItems'))
            ->types(static fn (TypeMapping $types) => $types->format('int-or-string', 'int|string'))
            ->authentication(static fn (Authentication $authentication) => $authentication->defaultRequirement(AuthRequirement::Required))
            ->defaultResponse($response)
            ->response('deleteItem', ResponseMapping::make()->noContent(), 'current')
            ->pagination('listItems', $pagination, 'current')
            ->parameters('listItems', $parameters, 'current')
            ->variant('listItems', OperationVariant::make('WatchItems')->fixedParameter('watch', true)->streaming(), 'current')
            ->transport('attach', Transport::UpgradedConnection)
            ->requestMedia('patchItem', 'application/merge-patch+json', 'application/json', 'APPLICATION/JSON')
            ->customizeClasses($customizer);
        $configuration = $definition->freeze($this->tempDir . '/sdk.php', $this->files);
        $source->revision('changed');
        $response->path('changed')->bigIntegersAsStrings(false);
        $pagination->perPageLimit(100);
        $parameters->required('limit');
        $definition->connector('ChangedConnector')->response('other', ResponseMapping::make());

        $this->assertSame(['current', 'legacy'], array_keys($configuration->sources));
        $this->assertSame('snapshot', $configuration->sources['current']->revision);
        $this->assertSame('ServiceConnector', $configuration->connector->name);
        $this->assertSame('service', $configuration->connector->connection);
        $this->assertSame(['X-Client' => 'sdk'], $configuration->connector->headers);
        $this->assertTrue($configuration->grouping->allTags);
        $this->assertSame('ListAvailableItems', $configuration->naming->operations[0]['name']);
        $this->assertSame('int|string', $configuration->types->rules[0]->type);
        $this->assertSame(AuthRequirement::Required, $configuration->authentication->defaultRequirement);
        $this->assertSame(['items'], $configuration->defaultResponse->path);
        $this->assertTrue($configuration->defaultResponse->bigIntegersAsStrings);
        $this->assertTrue($configuration->defaultResponse->withMedia([])->bigIntegersAsStrings);
        $this->assertTrue($configuration->defaultResponse->withMode(ResponseMode::JsonLines)->bigIntegersAsStrings);
        $this->assertFalse($configuration->responses[0]['value']->bigIntegersAsStrings);
        $this->assertCount(1, $configuration->responses);
        $this->assertSame(ResponseMode::NoContent, $configuration->responses[0]['value']->mode);
        $this->assertNull($configuration->pagination[0]['value']->perPageLimit);
        $this->assertSame('current', $configuration->parameters[0]['source']);
        $this->assertSame(['watch'], array_column($configuration->parameters[0]['value']->bindings, 'name'));
        $this->assertSame('WatchItems', $configuration->variants[0]['value']->name);
        $this->assertSame(Transport::StreamingResponse, $configuration->variants[0]['value']->transport);
        $this->assertSame(Transport::UpgradedConnection, $configuration->transports[0]['value']);
        $this->assertCount(2, $configuration->requestMedia['patchItem']);
        $this->assertSame([$customizer], $configuration->customizers);
    }

    public function testSourceSpecificResponseOverridesAreNotComparedBeforeSelection(): void
    {
        $configuration = SdkDefinition::make(OpenApiSource::file('api.json')->key('current'), 'Example\Sdk')
            ->defaultResponse(ResponseMapping::make()->stream())
            ->response('status', ResponseMapping::make()->noContent(), 'current')
            ->transport('status', Transport::Ordinary)
            ->freeze($this->tempDir . '/sdk.php', $this->files);

        $this->assertSame(ResponseMode::Stream, $configuration->defaultResponse->mode);
        $this->assertSame(ResponseMode::NoContent, $configuration->responses[0]['value']->mode);
    }

    #[DataProvider('primarySourceKeys')]
    public function testPrimarySourceSurvivesSortingWithoutChangingItsType(string $key): void
    {
        $configuration = SdkDefinition::make(OpenApiSource::file('api.json')->key($key), 'Example\Sdk')
            ->source(OpenApiSource::file('api.json')->key('0'))
            ->freeze($this->tempDir . '/sdk.php', $this->files);

        $this->assertSame($key, $configuration->primarySource);
        $this->assertSame(0, array_key_first($configuration->sources));
        $this->assertSame($key, $configuration->sources[$key]->entry->source);
    }

    /**
     * Provide textual and PHP-coerced numeric source keys.
     */
    public static function primarySourceKeys(): iterable
    {
        yield ['primary'];
        yield ['200'];
    }

    #[DataProvider('invalidDefinitions')]
    public function testInvalidDefinitionPoliciesFailBeforeProviderDecoding(callable $configure, string $message): void
    {
        $definition = SdkDefinition::make('api.json', 'Example\Sdk');
        $configure($definition);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);

        $definition->freeze($this->tempDir . '/sdk.php', $this->files);
    }

    /**
     * Provide duplicate, missing-source and malformed media policies.
     */
    public static function invalidDefinitions(): iterable
    {
        yield [static fn (SdkDefinition $definition) => $definition->source('api.json'), 'Duplicate source key'];
        yield [static fn (SdkDefinition $definition) => $definition->response('get', ResponseMapping::make(), 'missing'), 'source [missing]'];
        yield [static fn (SdkDefinition $definition) => $definition->response('get', ResponseMapping::make())->response('get', ResponseMapping::make()), 'Duplicate response rule'];
        yield [static fn (SdkDefinition $definition) => $definition->pagination('list', Pagination::page())->pagination('list', Pagination::page()), 'Duplicate pagination rule'];
        yield [static fn (SdkDefinition $definition) => $definition->parameters('get', ParameterMapping::make(), 'missing'), 'source [missing]'];
        yield [static fn (SdkDefinition $definition) => $definition->parameters('get', ParameterMapping::make())->parameters('get', ParameterMapping::make()), 'Duplicate parameters rule'];
        yield [static fn (SdkDefinition $definition) => $definition->variant('list', OperationVariant::make('Watch'))->variant('list', OperationVariant::make('Watch')), 'Duplicate variant rule'];
        yield [static fn (SdkDefinition $definition) => $definition->transport('get', Transport::Ordinary)->transport('get', Transport::StreamingResponse), 'Duplicate transport rule'];
        yield [static fn (SdkDefinition $definition) => $definition->requestMedia('get'), 'at least one media type'];
        yield [static fn (SdkDefinition $definition) => $definition->requestMedia('get', 'not-media'), 'Request media'];
        yield [static fn (SdkDefinition $definition) => $definition->requestMedia('get', 'text/plain')->requestMedia('get', 'application/json'), 'must be configured once'];
    }

    public function testDifferentVariantsOfOneOperationRemainSeparate(): void
    {
        $configuration = SdkDefinition::make('api.json', 'Example\Sdk')
            ->variant('get', OperationVariant::make('GetJson')->accept('application/json'))
            ->variant('get', OperationVariant::make('GetText')->accept('text/plain'))
            ->freeze($this->tempDir . '/sdk.php', $this->files);

        $this->assertSame(['GetJson', 'GetText'], array_map(static fn (array $rule): string => $rule['value']->name, $configuration->variants));
    }

    public function testAnEntryDocumentInsideOutputFailsBeforeParsing(): void
    {
        $this->files->makeDirectory($this->tempDir . '/generated');
        $this->files->put($this->tempDir . '/generated/api.json', '{}');
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('must be outside generated output');

        SdkDefinition::make('generated/api.json', 'Example\Sdk')->freeze($this->tempDir . '/sdk.php', $this->files);
    }
}
