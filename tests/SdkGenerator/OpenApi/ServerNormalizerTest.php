<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Definition\ConnectorConfiguration;
use Hypervel\SdkGenerator\Definition\OpenApiSource;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\DocumentLoader;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\ServerNormalizer;
use Hypervel\SdkGenerator\OpenApi\ReferenceResolver;
use Hypervel\SdkGenerator\OpenApi\SourceRepository;
use Hypervel\SdkGenerator\OpenApi\SourceStructure;
use Hypervel\SdkGenerator\OpenApi\YamlLoader;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_key_exists;

class ServerNormalizerTest extends TestCase
{
    public function testPrimaryIndexAndVariablesDoNotLeakIntoNestedOrAdditionalServers(): void
    {
        $settings = (new ConnectorConfiguration)->server(1, ['region' => 'eu'])->allowBaseUrlOverride();
        [$normalizer, $operations] = $this->source([
            'servers' => [
                ['url' => 'https://staging.example'],
                ['url' => 'https://{region}.example/v1/', 'description' => 'Regional API', 'variables' => [
                    'region' => ['default' => 'us', 'enum' => ['us', 'eu'], 'description' => 'Region'],
                ]],
            ],
            'paths' => ['/items' => ['get' => ['servers' => [
                ['url' => 'https://{region}.example/v2', 'variables' => ['region' => ['default' => 'other']]],
            ]]]],
        ], $settings);

        $root = $normalizer->root();
        $override = $normalizer->forOperation($operations[0], $root);

        $this->assertSame('https://eu.example/v1/', (string) $root->uri);
        $this->assertSame('https://{region}.example/v1/', $root->url);
        $this->assertSame('us', $root->variables['region']->default);
        $this->assertSame(['us', 'eu'], $root->variables['region']->enum);
        $this->assertSame('Region', $root->variables['region']->description);
        $this->assertSame('Regional API', $root->description);
        $this->assertSame($root, $normalizer->root());
        $this->assertSame('https://other.example/v2', (string) $override->uri);

        [$additional, $additionalOperations] = $this->source(['servers' => [['url' => 'https://other.example/v2']]], $settings, 'additional');
        $this->assertSame('https://other.example/v2', (string) $additional->forOperation($additionalOperations[0], $root)->uri);
    }

    #[DataProvider('rootDefaults')]
    public function testAutomaticRootSelection(array $document, ?string $origin, ?string $url, ?string $rootPath): void
    {
        $settings = new ConnectorConfiguration;

        if ($origin !== null) {
            $settings->origin($origin);
        }

        [$normalizer, $operations] = $this->source($document, $settings);
        $root = $normalizer->root();

        $this->assertSame($url, $root->uri === null ? null : (string) $root->uri);
        $this->assertSame($rootPath, $root->rootPath);
        $this->assertSame($url !== null, $root->isAbsolute());
        $this->assertNull($normalizer->forOperation($operations[0], $root));
    }

    /**
     * Provide absolute, document-relative and runtime-specific source roots.
     */
    public static function rootDefaults(): iterable
    {
        yield [[], null, null, '/'];
        yield [['servers' => []], null, null, '/'];
        yield [['servers' => [['url' => '../api']]], 'https://docs.example/spec/openapi.yaml', 'https://docs.example/api', null];
        yield [['servers' => [['url' => '/v1']]], 'https://docs.example/spec/openapi.yaml', 'https://docs.example/v1', null];
        yield [['servers' => [['url' => '//api.example/v1']]], 'https://docs.example/spec/openapi.yaml', 'https://api.example/v1', null];
        yield [['servers' => [['url' => '/v1'], ['url' => 'wss://events.example'], ['url' => 'https://api.example/v1']]], null, 'https://api.example/v1', null];
        yield [['servers' => [['url' => 'other'], ['url' => '/v1']]], null, null, null];
    }

    public function testOperationServersReplacePathServersBeforeValidation(): void
    {
        [$normalizer, $operations] = $this->source([
            'servers' => [['url' => 'https://api.example/v1']],
            'paths' => ['/items' => ['servers' => [], 'get' => ['servers' => [['url' => 'other']]]]],
        ], (new ConnectorConfiguration)->origin('https://docs.example/spec/openapi.yaml')->allowBaseUrlOverride());

        $this->assertSame('https://docs.example/spec/other', (string) $normalizer->forOperation($operations[0], $normalizer->root())->uri);
    }

    public function testReferencedPathServersRetainTheirLocationAndDoNotBorrowTheApiBase(): void
    {
        $this->files->put($this->tempDir . '/path.yaml', "servers:\n  - url: ../alternate\nget: {}\n");
        [$normalizer, $operations] = $this->source([
            'servers' => [['url' => 'https://api.example/v1']],
            'paths' => ['/items' => ['$ref' => 'path.yaml']],
        ], (new ConnectorConfiguration)->origin('https://docs.example/spec/openapi.yaml')->allowBaseUrlOverride());
        $server = $normalizer->forOperation($operations[0], $normalizer->root());

        $this->assertSame('https://docs.example/alternate', (string) $server->uri);
        $this->assertSame($this->tempDir . '/path.yaml', $server->rawSource->address->file);
        $this->assertSame('/servers/0', $server->rawSource->node->location->pointer);
    }

    #[DataProvider('sharedRoots')]
    public function testEqualSplitRootsFollowAReplacedConnectorBase(string $primary, string $additional, bool $runtime): void
    {
        $settings = $runtime
            ? (new ConnectorConfiguration)->withoutDefaultBaseUrl()
            : (new ConnectorConfiguration)->baseUrl('https://proxy.example/custom');
        [$first] = $this->source(['servers' => [['url' => $primary]]], $settings);
        [$second, $operations] = $this->source(['servers' => [['url' => $additional]]], $settings, 'additional');

        $this->assertNull($second->forOperation($operations[0], $first->root()));
        $this->assertSame($primary, $first->root()->uri === null ? $first->root()->rootPath : (string) $first->root()->uri);
    }

    /**
     * Provide shared absolute and cluster-relative roots, with caller replacements.
     */
    public static function sharedRoots(): iterable
    {
        yield ['https://api.example/v1/', 'https://API.EXAMPLE/v1', false];
        yield ['https://api.example/v1', 'https://api.example:443/v1/', true];
        yield ['/v1/', '/v1', true];
        yield ['/', '/', true];
    }

    #[DataProvider('invalidOverrides')]
    public function testUnusableOverridesReportTheirLocation(array $path, bool $allow, string $pointer, string $message): void
    {
        [$normalizer, $operations] = $this->source([
            'servers' => [['url' => 'https://api.example/v1']],
            'paths' => ['/items' => $path],
        ], (new ConnectorConfiguration)->baseUrl('https://proxy.example/v1')->allowBaseUrlOverride($allow));

        try {
            $normalizer->forOperation($operations[0], $normalizer->root());
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }

        $this->fail('An unusable server override was accepted.');
    }

    /**
     * Provide nested precedence, permission and unresolved-origin failures.
     */
    public static function invalidOverrides(): iterable
    {
        yield [['servers' => [], 'get' => (object) []], true, '/paths/~1items/servers', 'empty nested'];
        yield [['servers' => [['url' => 'https://other.example']], 'get' => ['servers' => []]], true, '/paths/~1items/get/servers', 'empty nested'];
        yield [['get' => ['servers' => [['url' => 'https://api.example/v1']]]], false, '/paths/~1items/get/servers/0', 'allowBaseUrlOverride'];
        yield [['get' => ['servers' => [['url' => '/other']]]], true, '/paths/~1items/get/servers/0', 'configured origin'];
    }

    #[DataProvider('unresolvedRoots')]
    public function testAdditionalUnresolvedRootsCannotBeComparedAsNull(string $primary, string $additional): void
    {
        [$first] = $this->source(['servers' => [['url' => $primary]]]);
        [$second, $operations] = $this->source(['servers' => [['url' => $additional]]], source: 'additional');
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('configured origin');

        $second->forOperation($operations[0], $first->root());
    }

    /**
     * Provide roots whose absolute relationship is not known.
     */
    public static function unresolvedRoots(): iterable
    {
        yield ['/v1', '/v2'];
        yield ['api', 'api'];
        yield ['https://api.example/v1', '/v1'];
    }

    #[DataProvider('invalidServers')]
    public function testInvalidServersFailAtTheirSourcePointer(mixed $servers, string $pointer): void
    {
        [$normalizer] = $this->source(['servers' => $servers]);

        try {
            $normalizer->root();
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);

            return;
        }

        $this->fail('An invalid source server was accepted.');
    }

    /**
     * Provide malformed source URLs, server fields and variable declarations.
     */
    public static function invalidServers(): iterable
    {
        yield [(object) [], '/servers'];
        yield [[null], '/servers/0'];
        yield [[(object) []], '/servers/0/url'];
        yield [[['url' => 'https://api.example', 'description' => 1]], '/servers/0/description'];
        yield [[['url' => 'https://api.example/%bad%']], '/servers/0/url'];
        yield [[['url' => 'https:/api']], '/servers/0/url'];
        yield [[['url' => 'https://api.example?query']], '/servers/0/url'];
        yield [[['url' => 'https://api.example#fragment']], '/servers/0/url'];
        yield [[['url' => 'wss://api.example']], '/servers'];
        yield [[['url' => 'https://{region}.example']], '/servers/0/url'];
        yield [[['url' => 'https://api.example/{']], '/servers/0/url'];
        yield [[['url' => '/', 'variables' => []]], '/servers/0/variables'];
        yield [[['url' => '/', 'variables' => ['region' => null]]], '/servers/0/variables/region'];
        yield [[['url' => '/', 'variables' => ['region' => (object) []]]], '/servers/0/variables/region/default'];
        yield [[['url' => '/', 'variables' => ['region' => ['default' => 'us', 'enum' => []]]]], '/servers/0/variables/region/enum'];
        yield [[['url' => '/', 'variables' => ['region' => ['default' => 'us', 'enum' => [1]]]]], '/servers/0/variables/region/enum/0'];
        yield [[['url' => '/', 'variables' => ['region' => ['default' => 'us', 'enum' => ['eu']]]]], '/servers/0/variables/region/default'];
    }

    #[DataProvider('invalidSelections')]
    public function testInvalidServerPoliciesFailAsDefinitionErrors(array $servers, int $index, array $values): void
    {
        [$normalizer] = $this->source(['servers' => $servers], (new ConnectorConfiguration)->server($index, $values));
        $this->expectException(InvalidDefinitionException::class);

        $normalizer->root();
    }

    /**
     * Provide missing indexes and stale or incompatible variable values.
     */
    public static function invalidSelections(): iterable
    {
        yield [[], 2, []];
        yield [[], 0, ['missing' => 'value']];
        yield [[['url' => '/']], 1, []];
        yield [[['url' => '/']], 0, ['missing' => 'value']];
        yield [[['url' => '/{region}', 'variables' => ['region' => ['default' => 'us', 'enum' => ['us']]]]], 0, ['region' => 'eu']];
    }

    #[DataProvider('swaggerServers')]
    public function testSwaggerServersUseTheSameSelectedServerModel(array $document, ?string $origin, ?string $url, ?string $rootPath): void
    {
        $settings = new ConnectorConfiguration;

        if ($origin !== null) {
            $settings->origin($origin);
        }

        [$normalizer] = $this->source(['swagger' => '2.0'] + $document, $settings);

        $this->assertSame($url, $normalizer->root()->uri === null ? null : (string) $normalizer->root()->uri);
        $this->assertSame($rootPath, $normalizer->root()->rootPath);
        $this->assertSame($url !== null, $normalizer->root()->isAbsolute());
    }

    /**
     * Provide Swagger origins without assuming the document's missing host or scheme.
     */
    public static function swaggerServers(): iterable
    {
        yield [['host' => 'api.example:8080', 'basePath' => '/v1', 'schemes' => ['ws', 'https']], null, 'https://api.example:8080/v1', null];
        yield [['host' => 'api.example', 'basePath' => '/v1'], null, null, null];
        yield [['host' => 'api.example', 'basePath' => '/v1'], 'https://docs.example/spec.json', 'https://api.example/v1', null];
        yield [['basePath' => '/v1', 'schemes' => ['http']], 'https://docs.example:8080/spec.json', 'http://docs.example:8080/v1', null];
        yield [['basePath' => '/v1', 'schemes' => ['http']], 'https://docs.example:443/spec.json', 'http://docs.example:443/v1', null];
        yield [['basePath' => '/v1'], null, null, '/v1'];
        yield [['basePath' => '/v1', 'schemes' => ['https']], null, null, '/v1'];
        yield [['basePath' => '//v1', 'schemes' => ['https']], null, null, '//v1'];
        yield [['basePath' => '//v1'], 'https://docs.example/spec.json', 'https://docs.example//v1', null];
    }

    public function testSwaggerOperationSchemesOverrideOnlyThatOperation(): void
    {
        [$normalizer, $operations] = $this->source([
            'swagger' => '2.0', 'host' => 'api.example', 'basePath' => '/v1', 'schemes' => ['https'],
            'paths' => ['/items' => ['get' => ['schemes' => ['http']], 'post' => (object) []]],
        ], (new ConnectorConfiguration)->allowBaseUrlOverride());

        $this->assertSame('http://api.example/v1', (string) $normalizer->forOperation($operations[0], $normalizer->root())->uri);
        $this->assertNull($normalizer->forOperation($operations[1], $normalizer->root()));
    }

    public function testHostlessSwaggerRootsShareTheCallersCompleteBaseWithoutInventingLocalhost(): void
    {
        [$first] = $this->source(['swagger' => '2.0', 'basePath' => '//v1/', 'schemes' => ['https']]);
        [$second, $operations] = $this->source(['swagger' => '2.0', 'basePath' => '//v1', 'schemes' => ['http']], source: 'additional');

        $this->assertNull($first->root()->uri);
        $this->assertNull($second->root()->uri);
        $this->assertNull($second->forOperation($operations[0], $first->root()));
        $this->assertSame('//v1/', $first->root()->rootPath);
    }

    public function testAnExplicitNonHttpServerIndexDoesNotFallThroughToAnotherServer(): void
    {
        [$normalizer] = $this->source(['servers' => [['url' => 'wss://events.example'], ['url' => 'https://api.example']]], (new ConnectorConfiguration)->server(0));
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('selected server must use HTTP');

        $normalizer->root();
    }

    public function testSwaggerServerSelectionRetainsTheIndexAndExplicitHostPort(): void
    {
        [$normalizer] = $this->source(['swagger' => '2.0', 'host' => '[::1]:443', 'schemes' => ['https', 'http']], (new ConnectorConfiguration)->server(1));

        $this->assertSame('http://[::1]:443/', (string) $normalizer->root()->uri);
    }

    #[DataProvider('invalidSwaggerServers')]
    public function testInvalidSwaggerServerFieldsAreSourceLocated(array $document, string $pointer): void
    {
        [$normalizer] = $this->source(['swagger' => '2.0'] + $document);

        try {
            $normalizer->root();
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);

            return;
        }

        $this->fail('Invalid Swagger server fields were accepted.');
    }

    /**
     * Provide malformed Swagger host, path and scheme fields.
     */
    public static function invalidSwaggerServers(): iterable
    {
        yield [['host' => 'https://api.example'], '/host'];
        yield [['host' => 'user@api.example'], '/host'];
        yield [['host' => 'api.example/v1'], '/host'];
        yield [['host' => ''], '/host'];
        yield [['basePath' => 'v1'], '/basePath'];
        yield [['basePath' => '/{version}'], '/basePath'];
        yield [['basePath' => '/v1?query'], '/basePath'];
        yield [['basePath' => '/bad%'], '/basePath'];
        yield [['schemes' => []], '/schemes'];
        yield [['schemes' => 'https'], '/schemes'];
        yield [['schemes' => ['ftp']], '/schemes/0'];
        yield [['schemes' => [false]], '/schemes/0'];
        yield [['schemes' => ['wss']], '/schemes'];
    }

    #[DataProvider('swaggerSelectionErrors')]
    public function testSwaggerDefinitionServerErrors(int $index, array $variables): void
    {
        [$normalizer] = $this->source(['swagger' => '2.0'], (new ConnectorConfiguration)->server($index, $variables));
        $this->expectException(InvalidDefinitionException::class);

        $normalizer->root();
    }

    /**
     * Provide an unavailable scheme index and variables unsupported by Swagger.
     */
    public static function swaggerSelectionErrors(): iterable
    {
        yield [1, []];
        yield [0, ['version' => 'v1']];
    }

    public function testOpenApi30RelativeQueriesAreNotLostDuringRootComparison(): void
    {
        [$first] = $this->source(['openapi' => '3.0.4', 'servers' => [['url' => '/v1?tenant=one']]]);
        [$second, $operations] = $this->source(['openapi' => '3.0.4', 'servers' => [['url' => '/v1?tenant=two']]], source: 'additional');
        $this->assertNull($first->root()->rootPath);
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('configured origin');

        $second->forOperation($operations[0], $first->root());
    }

    /**
     * Load a source through the real loaders, references and operation discovery.
     */
    private function source(array $document, ?ConnectorConfiguration $settings = null, string $source = 'primary'): array
    {
        if (! array_key_exists('swagger', $document)) {
            $document += ['openapi' => '3.1.2'];
        }

        $document += ['paths' => ['/items' => ['get' => (object) []]]];
        $file = $source . '.json';
        $this->writeDocument($file, $document);
        $configuration = OpenApiSource::file($file)->key($source)->freeze($this->tempDir . '/sdk.php');
        $sources = new SourceRepository($configuration, new DocumentLoader($this->files, new YamlLoader));
        $references = new ReferenceResolver($sources, new SourceStructure);
        $settings = ($settings ?? new ConnectorConfiguration)->freeze($this->tempDir . '/sdk.php', 'ExampleConnector');

        return [new ServerNormalizer($references, $settings, 'primary'), (new OperationDiscovery)->discover($references)];
    }
}
