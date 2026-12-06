<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\Authentication;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\EnumMode;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\OperationSelection;
use Hypervel\SdkGenerator\Definition\OperationVariant;
use Hypervel\SdkGenerator\Definition\Pagination;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\Generation\ModelCompiler;
use Hypervel\SdkGenerator\Generation\TypeSelector;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Model\ResponseDecoder;
use Hypervel\SdkGenerator\OpenApi\Model\SdkModel;
use Hypervel\SdkGenerator\OpenApi\Model\ValueCodec;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_map;
use function array_values;
use function explode;
use function Hypervel\Coroutine\parallel;
use function json_encode;
use function usleep;

class ModelCompilerTest extends TestCase
{
    protected ModelCompiler $compiler;

    /**
     * Create an isolated SDK component and its standalone compiler.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files->put($this->tempDir . '/sdk.php', '<?php');
        $this->write('composer.json', [
            'autoload' => ['psr-4' => ['Example\Sdk\\' => ['src/', 'generated/']]],
            'require' => ['php' => '^8.4', 'hypervel/data' => '^0.4', 'hypervel/saloon' => '^0.4', 'hypervel/support' => '^0.4'],
        ]);
        $this->compiler = new ModelCompiler(new DocumentLoader($this->files, new YamlLoader));
    }

    public function testAssemblyRetainsSourceQualifiedPoliciesAndOriginalExtensions(): void
    {
        $source = $this->document();
        $source['components']['schemas']['Token'] = ['type' => 'string', 'x-provider' => ['first']];
        $this->write('first.json', $source);
        $source['components']['schemas']['Token']['x-provider'] = ['second'];
        $this->write('second.json', $source);

        $model = $this->compile(SdkDefinition::make(OpenApiSource::file('first.json')->key('first'), 'Example\Sdk')
            ->source(OpenApiSource::file('second.json')->key('second'))
            ->types(static fn (TypeMapping $types) => $types->schema('Token', 'int', source: 'first')));

        $first = array_values($model->sources['first']->schemas)[0];
        $second = array_values($model->sources['second']->schemas)[0];
        $this->assertSame(['integer'], $first->composition->types);
        $this->assertSame(['string'], $second->composition->types);
        $this->assertNotSame($first->composition->use->key(), $second->composition->use->key());
        $this->assertSame('first', $first->composition->use->source->node->location->source);
        $this->assertSame('second', $second->composition->use->source->node->location->source);
        $this->assertSame(['first'], $model->sources['first']->registry->find('Token')->node->get('x-provider')->toNative());
        $this->assertSame(['second'], $model->sources['second']->registry->find('Token')->node->get('x-provider')->toNative());
        $this->assertCount(2, $model->groups);
    }

    public function testSelectionLoadsOnlyConsumedReferencesAndKeepsProviderVersions(): void
    {
        $source = $this->document();
        $source['components']['schemas']['Token'] = ['$ref' => 'token.yaml'];
        $source['paths']['/unused']['get'] = [
            'operationId' => 'unused',
            'responses' => ['200' => ['$ref' => 'missing.json']],
        ];
        $this->write('api.json', $source);
        $this->files->put($this->tempDir . '/token.yaml', "type: object\nproperties:\n  id:\n    type: integer\nrequired: [id]\n");
        $this->files->put($this->tempDir . '/unused.yaml', 'invalid: [');

        $model = $this->compile(SdkDefinition::make('api.json', 'Example\Sdk')
            ->operations(static fn (OperationSelection $operations) => $operations->includeOperations('getToken')));
        $api = $model->sources['default'];

        $this->assertSame('provider-2026', $api->info->version);
        $this->assertSame('Example API', $api->info->title);
        $this->assertSame(['getToken'], array_map(static fn ($operation) => $operation->source->id(), $api->operations));
        $this->assertSame([
            $this->tempDir . '/api.json' => hash_file('xxh128', $this->tempDir . '/api.json'),
            $this->tempDir . '/token.yaml' => hash_file('xxh128', $this->tempDir . '/token.yaml'),
        ], $api->inputs);
        $this->assertCount(2, $api->schemas);
        $this->assertDirectoryDoesNotExist($this->tempDir . '/generated');
    }

    #[DataProvider('additionalMethods')]
    public function testSelectedAdditionalOperationsFailEvenWhenSaloonRecognizesTheMethod(string $method): void
    {
        $source = $this->document();
        $source['openapi'] = '3.2.0';
        $source['paths'] = ['/pets' => ['additionalOperations' => [$method => ['operationId' => 'extraPets']]]];
        $this->write('api.json', $source);

        try {
            $this->compile(SdkDefinition::make('api.json', 'Example\Sdk'));
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame('/paths/~1pets/additionalOperations/' . $method, $exception->location->pointer);
            $this->assertStringContainsString('additionalOperations', $exception->getMessage());

            return;
        }

        $this->fail('A selected additional operation was accepted.');
    }

    /**
     * Supply an unknown method and an enum-backed method in the unsupported map.
     */
    public static function additionalMethods(): iterable
    {
        yield 'custom' => ['COPY'];
        yield 'known' => ['CONNECT'];
    }

    public function testDiagnosticSelectionSkipsOmittedBodiesAndCustomMethodsButRetainsVariants(): void
    {
        $source = $this->document();
        $source['openapi'] = '3.2.0';
        $source['paths']['/unused'] = [
            'get' => ['operationId' => 'unused', 'responses' => ['200' => ['$ref' => 'missing.json']]],
            'additionalOperations' => ['COPY' => ['operationId' => 'copyToken']],
        ];
        $this->write('api.json', $source);
        $definition = SdkDefinition::make('api.json', 'Example\Sdk')
            ->variant('getToken', OperationVariant::make('GetOtherToken'))
            ->transport('unused', Transport::StreamingResponse)
            ->freeze($this->tempDir . '/sdk.php', $this->files);
        $model = $this->compiler->compile($definition, new TypeSelector($definition->types), 'get*');

        $this->assertSame('get*', $model->only);
        $this->assertSame(2, $model->skippedOperations);
        $this->assertCount(1, $model->groups);
        $this->assertCount(2, $model->sources['default']->operations);
        $this->assertSame('GetOtherToken', $model->sources['default']->operations[1]->variant);
        $this->assertCount(1, $model->sources['default']->inputs);

        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('additionalOperations');
        $this->compiler->compile($definition, new TypeSelector($definition->types), 'copy*');
    }

    public function testDiagnosticSelectionRejectsNoMatchWithinConfiguredSelection(): void
    {
        $this->write('api.json', $this->document());
        $definition = SdkDefinition::make('api.json', 'Example\Sdk')->freeze($this->tempDir . '/sdk.php', $this->files);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('--only pattern [missing*] matches no selected operation');

        $this->compiler->compile($definition, new TypeSelector($definition->types), 'missing*');
    }

    public function testNumericSourceKeysPreservePrimaryIdentityAndExplicitAuthHelpers(): void
    {
        $primary = $this->document();
        $primary['paths'] = (object) [];
        $primary['servers'] = [['url' => 'https://primary.example.test']];
        $primary['components']['securitySchemes']['TokenAuth'] = ['type' => 'http', 'scheme' => 'bearer'];
        $this->write('primary.json', $primary);
        $other = $primary;
        $other['components'] = (object) [];
        $other['servers'] = [['url' => 'invalid unused server']];
        $this->write('other.json', $other);

        $model = $this->compile(SdkDefinition::make(OpenApiSource::file('primary.json')->key('200'), 'Example\Sdk')
            ->source(OpenApiSource::file('other.json')->key('0'))
            ->authentication(static fn (Authentication $authentication) => $authentication->scheme('TokenAuth', name: 'token', source: '200')));

        $this->assertSame('https://primary.example.test', (string) $model->server->uri);
        $this->assertSame('token', $model->sources[200]->security['TokenAuth']->name);
        $this->assertNotNull($model->sources[200]->server);
        $this->assertNull($model->sources[0]->server);
        $this->assertSame([], $model->sources[0]->security);
    }

    public function testUnqualifiedExplicitHelpersNeedOnlyExistInOneSource(): void
    {
        $source = $this->document();
        $source['components']['securitySchemes']['TokenAuth'] = ['type' => 'http', 'scheme' => 'bearer'];
        $this->write('first.json', $source);
        unset($source['components']['securitySchemes']);
        $this->write('second.json', $source);

        $model = $this->compile(SdkDefinition::make(OpenApiSource::file('first.json')->key('first'), 'Example\Sdk')
            ->source(OpenApiSource::file('second.json')->key('second'))
            ->authentication(static fn (Authentication $authentication) => $authentication->scheme('TokenAuth')));

        $this->assertArrayHasKey('TokenAuth', $model->sources['first']->security);
        $this->assertSame([], $model->sources['second']->security);
    }

    public function testStaleExplicitHelperFailsAfterEverySourceHasBeenChecked(): void
    {
        $this->write('api.json', $this->document());
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible target');

        $this->compile(SdkDefinition::make('api.json', 'Example\Sdk')
            ->authentication(static fn (Authentication $authentication) => $authentication->scheme('MissingAuth')));
    }

    public function testUnsupportedReachableHttpAuthenticationProducesALocatedWarning(): void
    {
        $source = $this->document();
        $source['security'] = [['custom' => []]];
        $source['components']['securitySchemes'] = [
            'custom' => ['type' => 'http', 'scheme' => 'custom-scheme'],
            'unused' => ['type' => 'http', 'scheme' => 'another-scheme'],
        ];
        $this->write('api.json', $source);
        $model = $this->compile(SdkDefinition::make('api.json', 'Example\Sdk'));

        $this->assertNull($model->sources['default']->security['custom']->authenticator);
        $this->assertCount(1, $model->warnings);
        $this->assertStringContainsString('Security scheme [custom]', $model->warnings[0]);
        $this->assertStringContainsString('/components/securitySchemes/custom', $model->warnings[0]);
        $this->assertStringContainsString('supply a handwritten Saloon authenticator', $model->warnings[0]);
    }

    public function testPublicPolicyOmitsUnrequestedHelpersWithoutDiscardingSecurityMetadata(): void
    {
        $source = $this->document();
        $source['security'] = [['TokenAuth' => []]];
        $source['components']['securitySchemes']['TokenAuth'] = ['type' => 'http', 'scheme' => 'bearer'];
        $this->write('api.json', $source);
        $definition = SdkDefinition::make('api.json', 'Example\Sdk')
            ->authentication(static fn (Authentication $authentication) => $authentication->defaultRequirement(AuthRequirement::Public));

        $model = $this->compile($definition);

        $this->assertSame([], $model->sources['default']->security);
        $this->assertSame([['TokenAuth' => []]], $model->sources['default']->operations[0]->security->alternatives);
        $this->assertSame(AuthRequirement::Public, $model->sources['default']->operations[0]->security->requirement);

        $definition->authentication(static fn (Authentication $authentication) => $authentication->scheme('TokenAuth'));

        $this->assertArrayHasKey('TokenAuth', $this->compile($definition)->sources['default']->security);
    }

    public function testIndependentSourceFailuresAreAggregatedDeterministically(): void
    {
        $this->write('z.json', ['openapi' => '3.1.0', 'info' => ['title' => false]]);
        $this->write('a.json', ['openapi' => '3.1.0', 'info' => ['title' => false]]);

        try {
            $this->compile(SdkDefinition::make(OpenApiSource::file('z.json')->key('z'), 'Example\Sdk')
                ->source(OpenApiSource::file('a.json')->key('a')));
        } catch (GenerationException $exception) {
            $messages = explode("\n", $exception->getMessage());
            $this->assertCount(2, $messages);
            $this->assertStringContainsString('a.json', $messages[0]);
            $this->assertStringContainsString('z.json', $messages[1]);

            return;
        }

        $this->fail('Invalid source metadata was accepted.');
    }

    #[DataProvider('nonSchemaPointers')]
    public function testTypePointersRejectConsumedContainers(string $pointer): void
    {
        $source = $this->document();
        $source['paths']['/token']['get']['parameters'] = [[
            'name' => 'filter', 'in' => 'query',
            'content' => ['application/json' => ['schema' => ['type' => 'string']]],
        ]];
        $source['paths']['/token']['get']['requestBody'] = [
            'content' => ['application/json' => ['schema' => ['type' => 'string']]],
        ];
        $source['paths']['/token']['get']['responses']['200']['headers']['X-Next'] = ['schema' => ['type' => 'string']];
        $this->write('api.json', $source);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('targets a non-schema position');

        $this->compile(SdkDefinition::make('api.json', 'Example\Sdk')
            ->types(static fn (TypeMapping $types) => $types->pointer($pointer, 'mixed')));
    }

    /**
     * Cover consumed containers whose schemas have separate addresses.
     */
    public static function nonSchemaPointers(): iterable
    {
        yield 'operation' => ['/paths/~1token/get'];
        yield 'parameter' => ['/paths/~1token/get/parameters/0'];
        yield 'parameter media' => ['/paths/~1token/get/parameters/0/content/application~1json'];
        yield 'request body' => ['/paths/~1token/get/requestBody'];
        yield 'response' => ['/paths/~1token/get/responses/200'];
        yield 'response header' => ['/paths/~1token/get/responses/200/headers/X-Next'];
    }

    public function testUnselectedContainerTypeRuleRemainsStaleWithoutLoadingItsReferences(): void
    {
        $source = $this->document();
        $source['paths']['/unused']['get'] = [
            'operationId' => 'unused',
            'parameters' => [['$ref' => 'missing.json']],
        ];
        $this->write('api.json', $source);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no eligible schema');

        $this->compile(SdkDefinition::make('api.json', 'Example\Sdk')
            ->operations(static fn (OperationSelection $operations) => $operations->includeOperations('getToken'))
            ->types(static fn (TypeMapping $types) => $types->pointer('/paths/~1unused/get/parameters/0', 'mixed')));
    }

    public function testSwaggerInlineParameterRemainsAnEligibleTypePosition(): void
    {
        $this->write('api.json', [
            'swagger' => '2.0',
            'info' => ['title' => 'Example', 'version' => '2'],
            'paths' => ['/token' => ['get' => [
                'operationId' => 'getToken',
                'parameters' => [['name' => 'token', 'in' => 'query', 'type' => 'string']],
                'responses' => ['204' => ['description' => 'No content']],
            ]]],
        ]);

        $model = $this->compile(SdkDefinition::make('api.json', 'Example\Sdk')
            ->types(static fn (TypeMapping $types) => $types->pointer('/paths/~1token/get/parameters/0', 'int|string')));

        $this->assertSame(['integer', 'string'], array_values($model->sources['default']->schemas)[0]->composition->types);
    }

    public function testListAndWatchCompileThroughOneSourceWithoutSharingPagination(): void
    {
        $source = $this->document();
        $source['components']['schemas']['Token'] = ['type' => 'array', 'items' => ['type' => 'string']];
        $source['paths']['/token']['get']['parameters'] = [
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']],
            ['name' => 'watch', 'in' => 'query', 'schema' => ['type' => 'boolean']],
        ];
        $this->write('api.json', $source);

        $model = $this->compile(SdkDefinition::make('api.json', 'Example\Sdk')
            ->pagination('getToken', Pagination::page(perPageParameter: null, items: []))
            ->variant('getToken', OperationVariant::make('WatchTokens')->fixedParameter('watch', true)->withoutPagination()->streaming()));
        [$ordinary, $watch] = $model->sources['default']->operations;

        $this->assertNotNull($ordinary->pagination);
        $this->assertSame(ResponseDecoder::Json, $ordinary->responses->branches[0]->value->decoder);
        $this->assertNull($watch->pagination);
        $this->assertSame(Transport::StreamingResponse, $watch->transport);
        $this->assertSame(ResponseDecoder::Stream, $watch->responses->branches[0]->value->decoder);
        $this->assertTrue($watch->fixedParameters[0]['value']->value);
        $this->assertCount(4, $model->sources['default']->schemas);
    }

    public function testFormCodecIsCheckedAgainstTheCompletedValueGraph(): void
    {
        $source = $this->document();
        $source['paths']['/token']['get']['requestBody'] = ['content' => ['multipart/form-data' => [
            'schema' => ['type' => 'object', 'properties' => ['metadata' => ['type' => 'object']]],
            'encoding' => ['metadata' => ['contentType' => 'text/plain']],
        ]]];
        $this->write('api.json', $source);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('incompatible with [text/plain]');

        $this->compile(SdkDefinition::make('api.json', 'Example\Sdk'));
    }

    public function testTypelessProviderShapesWorkAcrossFormsAndPagination(): void
    {
        $source = $this->document();
        $source['components']['schemas']['Token'] = ['properties' => [
            'items' => ['items' => ['properties' => ['id' => ['type' => 'integer']]]],
        ]];
        $source['paths']['/token']['get']['parameters'] = [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']]];
        $source['paths']['/token']['get']['requestBody'] = ['content' => ['multipart/form-data' => [
            'schema' => ['properties' => ['metadata' => ['properties' => ['name' => ['type' => 'string']]]]],
        ]]];
        $this->write('api.json', $source);

        $model = $this->compile(SdkDefinition::make('api.json', 'Example\Sdk')
            ->pagination('getToken', Pagination::page(perPageParameter: null, items: 'items')));
        $api = $model->sources['default'];
        $operation = $api->operations[0];
        $items = $operation->pagination->responses[0]->items;
        $field = $operation->body->form->fields['metadata'];

        $this->assertSame(['object'], $items->containers);
        $this->assertSame(['array'], $api->schemas[$items->schema->key()]->types);
        $this->assertNull($api->schemas[$items->schema->key()]->composition->types);
        $this->assertSame(ValueCodec::Json, $field->codec);
        $this->assertSame(['object'], $api->schemas[$field->schema->key()]->types);
    }

    #[DataProvider('fixedLiterals')]
    public function testFixedVariantsUseResolvedEnumAndConstContracts(array $schema, mixed $value, ?EnumMode $mode, ?string $error): void
    {
        $source = $this->document();
        $source['components']['schemas']['ParameterValue'] = $schema;
        $source['paths']['/token']['get']['parameters'] = [[
            'name' => 'value', 'in' => 'query',
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ParameterValue']]],
        ]];
        $this->write('api.json', $source);
        $definition = SdkDefinition::make('api.json', 'Example\Sdk')
            ->variant('getToken', OperationVariant::make('FixedToken')->fixedParameter('value', $value));

        if ($mode !== null) {
            $definition->types(static fn (TypeMapping $mapping) => $mapping->enum('ParameterValue', $mode));
        }

        if ($error !== null) {
            $this->expectException(InvalidDefinitionException::class);
            $this->expectExceptionMessage($error);
        }

        $model = $this->compile($definition);

        $this->assertSame(
            json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            json_encode($model->sources['default']->operations[1]->fixedParameters[0]['value']->toNative(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        );
    }

    /**
     * Cover membership, relaxed modes and value equality without validating nested schemas.
     */
    public static function fixedLiterals(): iterable
    {
        yield 'native member' => [['enum' => ['ready']], 'ready', null, null];
        yield 'native unknown' => [['enum' => ['ready']], 'future', null, 'enum contract'];
        yield 'open unknown' => [['enum' => ['ready']], 'future', EnumMode::Open, null];
        yield 'scalar unknown' => [['enum' => ['ready']], 'future', EnumMode::Scalar, null];
        yield 'open wrong kind' => [['enum' => ['ready']], false, EnumMode::Open, 'enum contract'];
        yield 'nullable without member' => [['type' => ['string', 'null'], 'enum' => ['ready']], null, null, null];
        yield 'enum integral equality' => [['enum' => [1]], 1.0, null, null];
        yield 'const integral equality' => [['type' => 'integer', 'const' => 1], 1.0, null, null];
        yield 'const different kind' => [['const' => 1], '1', null, 'differs from const'];
        yield 'const different value' => [['const' => 'ready'], 'pending', null, 'differs from const'];
        yield 'const despite open enum' => [['enum' => ['ready'], 'const' => 'ready'], 'future', EnumMode::Open, 'differs from const'];
        yield 'nested literal equality' => [['const' => ['id' => 1, 'values' => [true, null]]], (object) ['values' => [true, null], 'id' => 1.0], null, null];
        yield 'object versus list' => [['const' => (object) []], [], null, 'differs from const'];
        yield 'inferred object rejects scalar' => [['properties' => ['id' => ['type' => 'integer']]], 'ready', null, 'incompatible wire kind'];
    }

    public function testSharedCompilerKeepsConcurrentGenerationsIndependent(): void
    {
        $this->write('api.json', $this->document());
        $generate = function (string $type): SdkModel {
            return $this->compile(SdkDefinition::make('api.json', 'Example\Sdk')
                ->types(static fn (TypeMapping $types) => $types->schema('Token', $type))
                ->operations(static fn (OperationSelection $operations) => $operations->where(static function (): bool {
                    usleep(1000);

                    return true;
                })));
        };

        [$integer, $boolean] = parallel([
            static fn () => $generate('int'),
            static fn () => $generate('bool'),
        ]);

        $this->assertSame(['integer'], array_values($integer->sources['default']->schemas)[0]->composition->types);
        $this->assertSame(['boolean'], array_values($boolean->sources['default']->schemas)[0]->composition->types);
    }

    /**
     * Compile through public definition freezing and validate consumed type rules.
     */
    private function compile(SdkDefinition $definition): SdkModel
    {
        $configuration = $definition->freeze($this->tempDir . '/sdk.php', $this->files);
        $types = new TypeSelector($configuration->types);
        $model = $this->compiler->compile($configuration, $types);
        $types->validate();

        return $model;
    }

    /**
     * Provide a complete description with one named response schema.
     */
    private function document(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Example API', 'version' => 'provider-2026'],
            'servers' => [['url' => 'https://api.example.test']],
            'paths' => ['/token' => ['get' => [
                'operationId' => 'getToken',
                'responses' => ['200' => [
                    'description' => 'Token',
                    'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Token']]],
                ]],
            ]]],
            'components' => ['schemas' => ['Token' => ['type' => 'string']]],
        ];
    }

    /**
     * Write a committed-source-shaped JSON file in the temporary component.
     */
    private function write(string $path, array $value): void
    {
        $this->files->put($this->tempDir . '/' . $path, json_encode($value, JSON_THROW_ON_ERROR));
    }
}
