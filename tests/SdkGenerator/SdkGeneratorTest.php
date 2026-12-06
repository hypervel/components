<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator;

use Composer\Autoload\ClassLoader;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Hypervel\Data\Data;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Saloon\Http\Response;
use Hypervel\SdkGenerator\Definition\Naming;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Definition\OperationSelection;
use Hypervel\SdkGenerator\Definition\ResponseMapping;
use Hypervel\SdkGenerator\Definition\SpecPatch;
use Hypervel\SdkGenerator\Definition\TypeMapping;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Output\Manifest;
use Hypervel\SdkGenerator\Output\OutputManager;
use Hypervel\SdkGenerator\SdkDefinition;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_map;
use function class_exists;
use function glob;
use function json_decode;
use function str_replace;
use function strtolower;
use function strtoupper;
use function ucfirst;

class SdkGeneratorTest extends TestCase
{
    #[DataProvider('supportedDocuments')]
    public function testSupportedDocumentsGenerateExecutableRequests(string $version, string $format, string $method): void
    {
        $namespace = __NAMESPACE__ . '\Version' . str_replace('.', '', $version) . ucfirst($method);
        $layout = $this->packageLayout($namespace);
        $this->writeDocument('models.json', ['Row' => [
            'type' => 'object', 'required' => ['id'],
            'properties' => ['id' => ['type' => 'integer']],
        ]]);
        $schema = ['type' => 'array', 'items' => ['$ref' => 'models.json#/Row']];
        $legacy = $version === '2.0';
        $operation = [
            'operationId' => 'listRows', 'tags' => ['Rows'],
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'required' => true] + ($legacy ? ['type' => 'string'] : ['schema' => ['type' => 'string']]),
                ['name' => 'limit', 'in' => 'query'] + ($legacy ? ['type' => 'integer'] : ['schema' => ['type' => 'integer']]),
            ],
            'responses' => ['200' => ['description' => 'Rows'] + ($legacy
                ? ['schema' => $schema]
                : ['content' => ['application/json' => ['schema' => $schema]]])],
        ];
        $document = [
            $legacy ? 'swagger' : 'openapi' => $version,
            'info' => ['title' => 'Version matrix', 'version' => '1'],
            'paths' => ['/rows/{id}' => [$method => $operation]],
        ] + ($legacy
            ? ['schemes' => ['https'], 'host' => 'provider.test', 'produces' => ['application/json']]
            : ['servers' => [['url' => 'https://provider.test']]]);
        $file = 'api.' . $format;

        if ($format === 'yaml') {
            $this->files->put($this->tempDir . '/' . $file, Yaml::dump($document));
        } else {
            $this->writeDocument($file, $document);
        }

        $configuration = SdkDefinition::make($file, $namespace)->freeze($layout->definition, $this->files);
        $generator = $this->sdkGenerator();
        $sdk = $generator->generate($configuration);
        $this->assertSame($sdk->manifest->json(), $generator->generate($configuration)->manifest->json());
        $loader = new ClassLoader;
        $loader->addPsr4($namespace . '\\', $sdk->stage);
        $loader->register();

        try {
            $requestClass = $namespace . '\Requests\Rows\ListRows';
            $request = new $requestClass(id: 'one/two', limit: 0);
            $this->assertSame(strtoupper($method), $request->method()->value);
            $this->assertSame('/rows/one%2Ftwo?limit=0', $request->resolveEndpoint());
            $this->assertSame('application/json', $request->headers()['Accept']);
            $rows = $request->createDtoFromResponse(new Response(new PsrResponse(
                200,
                ['Content-Type' => 'application/json'],
                '[{"id":1},{"id":2}]',
            )));
            $this->assertCount(2, $rows);
            $this->assertInstanceOf(Data::class, $rows[0]);
            $this->assertSame([1, 2], array_map(static fn ($row) => $row->id, $rows));
        } finally {
            $loader->unregister();
        }
    }

    /**
     * Cover each supported feature line through generation and wire conversion.
     */
    public static function supportedDocuments(): array
    {
        return [
            'Swagger YAML' => ['2.0', 'yaml', 'get'],
            'OpenAPI 3.0 JSON' => ['3.0.4', 'json', 'get'],
            'OpenAPI 3.1 YAML' => ['3.1.2', 'yaml', 'get'],
            'OpenAPI 3.2 shared surface' => ['3.2.0', 'json', 'get'],
            'OpenAPI 3.2 query' => ['3.2.0', 'json', 'query'],
        ];
    }

    public function testBracketedArrayPolicyReachesGeneratedRequests(): void
    {
        $namespace = __NAMESPACE__ . '\BracketedQuery';
        $layout = $this->packageLayout($namespace);
        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'Query arrays', 'version' => '1'],
            'servers' => [['url' => 'https://provider.test']],
            'paths' => ['/items' => ['get' => [
                'operationId' => 'listItems', 'tags' => ['Items'],
                'parameters' => [
                    ['name' => 'ids', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'integer']]],
                    ['name' => 'filter', 'in' => 'query', 'schema' => ['type' => 'string']],
                ],
                'responses' => ['204' => ['description' => 'No content']],
            ]]],
        ]);
        $configuration = SdkDefinition::make('api.json', $namespace)
            ->bracketedArrays()
            ->freeze($layout->definition, $this->files);
        $sdk = $this->sdkGenerator()->generate($configuration);

        require $sdk->stage . '/Support/Parameters.php';
        require $sdk->stage . '/Requests/Items/ListItems.php';
        $requestClass = $namespace . '\Requests\Items\ListItems';
        $request = new $requestClass(ids: [0, 2], filter: 'Any');

        $this->assertSame('/items?ids%5B%5D=0&ids%5B%5D=2&filter=Any', $request->resolveEndpoint());
    }

    public function testExternalDiscriminatorAliasesProduceFiniteResponseTypes(): void
    {
        $layout = $this->packageLayout();
        $this->writeDocument('models.json', [
            'Action' => [
                'type' => 'object', 'properties' => ['type' => ['type' => 'string']], 'required' => ['type'],
                'discriminator' => ['propertyName' => 'type', 'mapping' => ['assign' => '#/AssignAlias', 'unassign' => '#/Unassign']],
            ],
            'Assign' => ['allOf' => [['$ref' => '#/Action']], 'properties' => ['id' => ['type' => 'integer']], 'required' => ['id']],
            'AssignAlias' => ['$ref' => '#/Assign'],
            'Unassign' => ['allOf' => [['$ref' => '#/Action']]],
        ]);
        $paths = [];

        foreach (['Action', 'Assign'] as $name) {
            $paths['/' . strtolower($name)]['get'] = [
                'operationId' => 'get' . $name, 'tags' => ['Actions'],
                'responses' => ['200' => ['description' => 'Action', 'content' => ['application/json' => [
                    'schema' => ['$ref' => 'models.json#/' . $name],
                ]]]],
            ];
        }

        $this->writeDocument('api.json', [
            'openapi' => '3.0.4', 'info' => ['title' => 'Actions', 'version' => '1'],
            'servers' => [['url' => 'https://provider.test']], 'paths' => $paths,
        ]);
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')->freeze($layout->definition, $this->files);
        $sdk = $this->sdkGenerator()->generate($configuration);

        $this->assertSame(2, $sdk->selectedOperations);
        $this->assertFileExists($sdk->stage . '/Requests/Actions/GetAction.php');
        $this->assertFileExists($sdk->stage . '/Requests/Actions/GetAssign.php');
    }

    public function testGenerationStagesDeterministicFilesWithoutLoadingThem(): void
    {
        $this->source();
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')->freeze($this->tempDir . '/sdk.php', $this->files);
        $generator = $this->sdkGenerator();
        $first = $generator->generate($configuration);
        $second = $generator->generate($configuration);

        $this->assertSame($first->manifest->json(), $second->manifest->json());
        $this->assertNotSame($first->stage, $second->stage);
        $this->assertSame(2, $first->selectedOperations);
        $this->assertSame(0, $first->skippedOperations);
        $this->assertDirectoryDoesNotExist($configuration->package->output);
        $this->assertFalse(class_exists('Test\Sdk\Requests\Tokens\GetToken', false));
        $this->assertStringNotContainsString($this->tempDir, $first->manifest->json());

        foreach ($first->manifest->files as $path => $hash) {
            $this->assertSame($this->files->get($first->stage . '/' . $path), $this->files->get($second->stage . '/' . $path));
            $this->assertSame($hash, hash_file('xxh128', $first->stage . '/' . $path));
        }

        $this->assertSame($first->manifest->files, Manifest::ownedFiles($first->manifest->json(), $configuration->package));
    }

    public function testMovedOperationsUseTheirNewPathsAndRecordBothPatchPointers(): void
    {
        $this->source();
        $source = OpenApiSource::file('api.json')
            ->patch(SpecPatch::add('/paths/~1credentials', (object) [], 'Add the corrected path'))
            ->patch(SpecPatch::move('/paths/~1token/get', '/paths/~1credentials/get', 'Correct the token endpoint'));
        $configuration = SdkDefinition::make($source, 'Test\Sdk')->freeze($this->tempDir . '/sdk.php', $this->files);
        $sdk = $this->sdkGenerator()->generate($configuration);
        $request = $this->files->get($sdk->stage . '/Requests/Tokens/GetToken.php');
        $manifest = json_decode($sdk->manifest->json(), associative: true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(2, $sdk->selectedOperations);
        $this->assertStringContainsString("'/credentials'", $request);
        $this->assertStringNotContainsString("'/token'", $request);
        $this->assertArrayNotHasKey('from', $manifest['patches'][0]);
        $this->assertSame('move', $manifest['patches'][1]['operation']);
        $this->assertSame('/paths/~1token/get', $manifest['patches'][1]['from']);
        $this->assertSame('/paths/~1credentials/get', $manifest['patches'][1]['pointer']);
    }

    public function testPartialGenerationSkipsOnlyUnmatchedRulesAndCannotInstall(): void
    {
        $this->source();
        $builder = SdkDefinition::make('api.json', 'Test\Sdk')
            ->response('status', ResponseMapping::make()->noContent())
            ->types(static fn (TypeMapping $types) => $types->schema('Unused', 'string'))
            ->naming(static fn (Naming $names) => $names->operation('status', 'ReadStatus'));
        $configuration = $builder->freeze($this->tempDir . '/sdk.php', $this->files);
        $sdk = $this->sdkGenerator()->generate($configuration, 'get*');

        $this->assertSame('get*', $sdk->only);
        $this->assertSame(1, $sdk->selectedOperations);
        $this->assertSame(1, $sdk->skippedOperations);
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('cannot be installed');

        (new OutputManager($this->files))->install($sdk, []);
    }

    public function testFullGenerationStillRejectsUnusedNamingOverrides(): void
    {
        $this->source();
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')
            ->naming(static fn (Naming $names) => $names->operation('missing', 'ReadStatus'))
            ->freeze($this->tempDir . '/sdk.php', $this->files);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('missing');

        try {
            $this->sdkGenerator()->generate($configuration);
        } finally {
            $this->assertSame([], glob($this->tempDir . '/.generated.hypervel-sdk-stage-*'));
        }
    }

    public function testPartialGenerationKeepsSelectedSemanticErrors(): void
    {
        $this->source();
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')
            ->response('getToken', ResponseMapping::make()->path('absent'))
            ->freeze($this->tempDir . '/sdk.php', $this->files);
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('requires a known object or array container');

        $this->sdkGenerator()->generate($configuration, 'get*');
    }

    public function testPartialPatternCannotReincludeAnOperationExcludedByDefinition(): void
    {
        $this->source();
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')
            ->operations(static fn (OperationSelection $operations) => $operations->excludeOperations('status'))
            ->freeze($this->tempDir . '/sdk.php', $this->files);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('matches no selected operation');

        $this->sdkGenerator()->generate($configuration, 'status');
    }

    public function testHandwrittenCollisionIsDetectedWithoutExecutingTheFile(): void
    {
        $this->source();
        $this->files->makeDirectory($this->tempDir . '/src');
        $this->files->put($this->tempDir . '/src/collision.php', '<?php namespace Test\Sdk\Requests\Tokens; throw new \LogicException("must not execute"); class GetToken {}');
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')->freeze($this->tempDir . '/sdk.php', $this->files);
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('collides with handwritten declaration');

        $this->sdkGenerator()->generate($configuration);
    }

    public function testGeneratedConditionalImportsRequireDirectComponentDependencies(): void
    {
        $this->source();
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')
            ->response('getToken', ResponseMapping::make()->stream())
            ->freeze($this->tempDir . '/sdk.php', $this->files);
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('psr/http-message');

        $this->sdkGenerator()->generate($configuration);
    }

    public function testInvalidCustomizedPhpLeavesNoStageOrInstalledFiles(): void
    {
        $this->source();
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')
            ->customizeClasses(static function (GeneratedType $type): void {
                $type->type()->addMethod('invalid')->setBody('return (;');
            })
            ->freeze($this->tempDir . '/sdk.php', $this->files);
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('Invalid generated PHP');

        try {
            $this->sdkGenerator()->generate($configuration);
        } finally {
            $this->assertSame([], glob($this->tempDir . '/.generated.hypervel-sdk-stage-*'));
            $this->assertDirectoryDoesNotExist($this->tempDir . '/generated');
        }
    }

    public function testDefinitionLoaderUsesTheDefinitionDirectoryNotTheWorkingDirectory(): void
    {
        $this->source();
        $this->files->put($this->tempDir . '/sdk.php', "<?php return \\Hypervel\\SdkGenerator\\SdkDefinition::make('api.json', 'Test\\Sdk');");
        $configuration = $this->sdkGenerator()->definition($this->tempDir);

        $this->assertSame($this->tempDir . '/generated', $configuration->package->output);
        $this->assertSame($this->tempDir . '/api.json', $configuration->sources['default']->entry->file);

        $this->files->put($this->tempDir . '/sdk.php', '<?php return [];');
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('must return an SdkDefinition');
        $this->sdkGenerator()->definition($this->tempDir);
    }

    public function testFailedCleanupDoesNotHideTheOriginalGenerationError(): void
    {
        $this->source();
        $configuration = SdkDefinition::make('api.json', 'Test\Sdk')->freeze($this->tempDir . '/sdk.php', $this->files);
        $failure = new RuntimeException('cannot write staged PHP');
        $files = new class($failure) extends Filesystem {
            /**
             * Retain the original write failure for identity checks.
             */
            public function __construct(private RuntimeException $failure)
            {
            }

            /**
             * Fail the generated-file write through the ordinary filesystem boundary.
             * @param mixed $contents
             */
            public function put(string $path, $contents, bool $lock = false): int|false
            {
                throw $this->failure;
            }

            /**
             * Simulate the same filesystem refusing staging cleanup.
             */
            public function deleteDirectory(string $directory, bool $preserve = false): bool
            {
                return false;
            }
        };

        try {
            $this->sdkGenerator($files)->generate($configuration);
            $this->fail('The write failure was ignored.');
        } catch (GenerationException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
            $this->assertStringContainsString('cannot write staged PHP', $exception->getMessage());
            $this->assertStringContainsString('Stage cleanup failed', $exception->getMessage());
        }
    }

    /**
     * Create two ordinary operations and a named scalar response.
     */
    private function source(): void
    {
        $this->packageLayout();
        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'SDK test', 'version' => 'provider-1'],
            'servers' => [['url' => 'https://api.example.test']],
            'paths' => [
                '/token' => ['get' => ['operationId' => 'getToken', 'tags' => ['Tokens'], 'responses' => ['200' => [
                    'description' => 'Token', 'content' => ['application/json' => ['schema' => ['type' => 'string']]],
                ]]]],
                '/status' => ['get' => ['operationId' => 'status', 'responses' => ['204' => ['description' => 'Ready']]]],
            ],
        ]);
    }
}
