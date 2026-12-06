<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Saloon\Http\OAuth2\GetClientCredentialsTokenBasicAuthRequest;
use Hypervel\Saloon\Http\OAuth2\GetClientCredentialsTokenRequest;
use Hypervel\Saloon\Http\Response;
use Hypervel\Saloon\SaloonManager;
use Hypervel\SdkGenerator\Definition\Authentication;
use Hypervel\SdkGenerator\Definition\OAuthFlow;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\Artifacts\OAuthGenerator;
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
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use SensitiveParameter;

use function array_map;
use function basename;
use function hash;
use function method_exists;

class OAuthGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    public function testFlowsAreSeparateAndResolveFixedEndpointsWithoutRequestingScopes(): void
    {
        [$authorization, $credentials] = $this->generate('Fixed', 'https://api.example.test/v1/');
        $connector = new $authorization('client', 'secret', 'https://app.example.test/callback');
        $config = $connector->oauthConfig();

        $this->assertSame('https://api.example.test/authorize?audience=api', $config->authorizeEndpoint);
        $this->assertSame('https://api.example.test/v1/token', $config->tokenEndpoint);
        $this->assertSame('https://auth.example.test/refresh', $config->refreshEndpoint);
        $this->assertSame([], $config->defaultScopes);
        $this->assertTrue($config->allowBaseUrlOverride);
        $this->assertSame('read:items', $authorization::READ_ITEMS);
        $this->assertFalse(method_exists($credentials, 'refreshAccessToken'));
        $this->assertCount(1, (new ReflectionMethod($authorization, '__construct'))->getParameters()[1]->getAttributes(SensitiveParameter::class));
        $this->assertNull($connector->authenticator());
        $this->assertSame([], $connector->headers());

        $url = (string) $connector->authorizationUrl([$authorization::READ_ITEMS], state: 'state');
        $this->assertStringStartsWith('https://api.example.test/authorize?audience=api&', $url);
        $this->assertStringContainsString('scope=read%3Aitems', $url);

        $other = new $authorization('other-client', 'other-secret', 'https://other.test/callback', baseUrl: 'https://self-managed.test/gitlab/');
        $this->assertSame('https://self-managed.test/authorize?audience=api', $other->oauthConfig()->authorizeEndpoint);
        $this->assertSame('https://self-managed.test/gitlab/token', $other->oauthConfig()->tokenEndpoint);
        $this->assertSame('https://auth.example.test/refresh', $other->oauthConfig()->refreshEndpoint);
        $this->assertSame('https://api.example.test/v1/token', $config->tokenEndpoint);
        $this->assertSame('secret', $config->clientSecret);
        $this->assertSame('other-secret', $other->oauthConfig()->clientSecret);
        $this->assertNotSame($config, $other->oauthConfig());
    }

    public function testFixedServersWithAbsoluteEndpointsDoNotExposeAnUnusedBaseUrl(): void
    {
        [$authorization, $credentials] = $this->generate('Absolute', 'https://api.example.test/', endpoints: [
            'authorizationUrl' => 'https://auth.example.test/authorize',
            'tokenUrl' => 'https://auth.example.test/token',
        ]);

        foreach ([$authorization, $credentials] as $class) {
            $names = array_map(static fn ($parameter): string => $parameter->getName(), (new ReflectionMethod($class, '__construct'))->getParameters());
            $this->assertNotContains('baseUrl', $names);
        }

        $connector = new $authorization('client', 'secret', 'https://app.example.test/callback');
        $this->assertSame('https://api.example.test/', $connector->resolveBaseUrl());
        $this->assertSame('https://auth.example.test/authorize', $connector->oauthConfig()->authorizeEndpoint);
        $this->assertSame('https://auth.example.test/token', $connector->oauthConfig()->tokenEndpoint);
    }

    #[DataProvider('runtimeBases')]
    public function testRuntimeEndpointsRetainRfcPathAndTrailingSlashSemantics(string $base, string $token): void
    {
        [$authorization] = $this->generate('Runtime' . hash('xxh128', $base), null);
        $first = new $authorization('first-client', 'first-secret', 'https://first.test/callback', $base);
        $second = new $authorization('second-client', 'second-secret', 'https://second.test/callback', 'https://other.test/root/');

        $this->assertSame($token, $first->oauthConfig()->tokenEndpoint);
        $this->assertSame('https://other.test/root/token', $second->oauthConfig()->tokenEndpoint);
        $this->assertSame('first-secret', $first->oauthConfig()->clientSecret);
        $this->assertSame('second-secret', $second->oauthConfig()->clientSecret);
        $this->assertNotSame($first->oauthConfig(), $second->oauthConfig());
        $this->assertSame($first->oauthConfig(), $first->oauthConfig());
    }

    /**
     * Cover resolution against a directory URL and a resource URL.
     */
    public static function runtimeBases(): iterable
    {
        yield ['https://api.example.test/v1/', 'https://api.example.test/v1/token'];
        yield ['https://api.example.test/v1', 'https://api.example.test/token'];
    }

    #[DataProvider('clientAuthentication')]
    public function testSelectedClientCredentialsTraitOwnsCredentialPlacement(bool $basic, string $requestClass): void
    {
        [$class] = $this->generate(
            $basic ? 'Basic' : 'Form',
            'https://api.example.test/v1/',
            static function (Authentication $auth) use ($basic): void {
                $auth->oauth('provider', [OAuthFlow::ClientCredentials]);

                if ($basic) {
                    $auth->clientCredentialsBasicAuth('provider');
                }
            }
        );
        $connector = new $class('client', 'secret');
        $response = Double::for(Response::class)->strict();
        $manager = Double::for(SaloonManager::class)->strict();
        Container::getInstance()->instance('saloon', $manager);
        $manager->expects('send')->with(Argument::same($connector), Argument::capture($request), null)->returns($response);

        $this->assertSame($response, $connector->getAccessToken(returnResponse: true));
        $this->assertInstanceOf($requestClass, $request);
        $this->assertSame('https://api.example.test/v1/token', $request->resolveEndpoint());
    }

    /**
     * Cover both supported credential placements through Saloon's real grant method.
     */
    public static function clientAuthentication(): iterable
    {
        yield [false, GetClientCredentialsTokenRequest::class];
        yield [true, GetClientCredentialsTokenBasicAuthRequest::class];
    }

    public function testEmptyFlowSelectionOmitsAcquisitionConnectors(): void
    {
        $this->assertSame([], $this->generate(
            'Disabled',
            null,
            static fn (Authentication $auth) => $auth->oauth('provider', [])
        ));
    }

    public function testCollidingScopeConstantsNeedAnExplicitNamingDecision(): void
    {
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('OAuth scopes collide as [READ_ITEMS]');
        $this->generate('Collision', null, scopes: ['read:items' => 'Read', 'read-items' => 'Other']);
    }

    /**
     * Load generated OAuth connectors from a temporary SDK component.
     */
    private function generate(string $name, ?string $server, ?Closure $configure = null, array $scopes = ['read:items' => 'Read items.'], array $endpoints = []): array
    {
        $namespace = __NAMESPACE__ . '\\' . $name;
        $layout = $this->packageLayout($namespace);
        $document = [
            'openapi' => '3.1.0', 'info' => ['title' => 'OAuth', 'version' => '1'],
            'paths' => ['/value' => ['get' => ['operationId' => 'getValue', 'security' => [['provider' => []]],
                'responses' => ['204' => ['description' => 'No content']],
            ]]],
            'components' => ['securitySchemes' => ['provider' => ['type' => 'oauth2', 'flows' => [
                'authorizationCode' => ['authorizationUrl' => $endpoints['authorizationUrl'] ?? '../authorize?audience=api', 'tokenUrl' => $endpoints['tokenUrl'] ?? 'token',
                    'refreshUrl' => 'https://auth.example.test/refresh', 'scopes' => $scopes],
                'clientCredentials' => ['tokenUrl' => $endpoints['tokenUrl'] ?? 'token', 'scopes' => $scopes],
            ]]]],
        ];

        if ($server !== null) {
            $document['servers'] = [['url' => $server]];
        }

        $this->writeDocument('api.json', $document);
        $builder = SdkDefinition::make('api.json', $namespace);

        if ($configure !== null) {
            $builder->authentication($configure);
        }

        $definition = $builder->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());
        $result = [];

        foreach ((new OAuthGenerator($context))->generate() as $artifact) {
            $path = $this->tempDir . '/' . basename($artifact->path());
            $this->files->put($path, $renderer->render($artifact));
            require $path;
            $result[] = $artifact->className();
        }

        return $result;
    }
}
