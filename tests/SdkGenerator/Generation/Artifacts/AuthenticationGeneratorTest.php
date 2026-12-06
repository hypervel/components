<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation\Artifacts;

use Hypervel\Saloon\Http\Auth\BasicAuthenticator;
use Hypervel\Saloon\Http\Auth\CertificateAuthenticator;
use Hypervel\Saloon\Http\Auth\CookieAuthenticator;
use Hypervel\Saloon\Http\Auth\HeaderAuthenticator;
use Hypervel\Saloon\Http\Auth\MultiAuthenticator;
use Hypervel\Saloon\Http\Auth\QueryAuthenticator;
use Hypervel\Saloon\Http\Auth\TokenAuthenticator;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\Artifacts\AuthenticationGenerator;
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
use ReflectionMethod;
use SensitiveParameter;

use function get_class_methods;

class AuthenticationGeneratorTest extends TestCase
{
    use VerifiesDoubles;

    public function testFactoriesReturnNativeAuthenticatorsWithRuntimeCredentials(): void
    {
        $class = $this->generate('Factories', [
            'apiKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'],
            'queryKey' => ['type' => 'apiKey', 'in' => 'query', 'name' => 'api_key'],
            'session' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'session'],
            'basic' => ['type' => 'http', 'scheme' => 'basic'],
            'bearer' => ['type' => 'http', 'scheme' => 'bearer'],
            'certificate' => ['type' => 'mutualTLS'],
        ], [['apiKey' => []], ['queryKey' => []], ['session' => []], ['basic' => []], ['bearer' => []], ['certificate' => []]]);

        $this->assertEquals(new HeaderAuthenticator('key', 'X-Key'), $class::apiKey('key'));
        $this->assertEquals(new QueryAuthenticator('api_key', 'query'), $class::queryKey('query'));
        $this->assertEquals(new CookieAuthenticator('session', 'cookie'), $class::session('cookie'));
        $this->assertEquals(new BasicAuthenticator('user', 'password'), $class::basic('user', 'password'));
        $this->assertEquals(new TokenAuthenticator('token'), $class::bearer('token'));
        $this->assertEquals(new CertificateAuthenticator('/certificate.pem'), $class::certificate('/certificate.pem'));
        $this->assertCount(1, (new ReflectionMethod($class, 'bearer'))->getParameters()[0]->getAttributes(SensitiveParameter::class));
    }

    public function testAndRequirementComposesCallerSelectedAuthenticators(): void
    {
        $class = $this->generate('Combined', [
            'apiKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'],
            'bearer' => ['type' => 'http', 'scheme' => 'bearer'],
        ], [['bearer' => [], 'apiKey' => []]]);
        $authenticator = $class::apiKeyAndBearer($class::apiKey('key'), $class::bearer('token'));
        $pending = Double::for(PendingRequest::class)->strict();
        $pending->expects('replaceHeaders')->with(['X-Key' => 'key'])->ordered();
        $pending->expects('replaceHeaders')->with(['Authorization' => 'Bearer token'])->ordered();

        $this->assertInstanceOf(MultiAuthenticator::class, $authenticator);
        $authenticator->set($pending);
    }

    public function testPublicOperationsDoNotProduceUnusedAuthenticationFactories(): void
    {
        $this->assertNull($this->generate('PublicApi', [
            'unused' => ['type' => 'http', 'scheme' => 'basic'],
        ], []));
    }

    public function testNtlmRequiresACallerSuppliedAuthenticatorWithoutABuiltinFactory(): void
    {
        $this->assertNull($this->generate('CustomAuthentication', [
            'windows' => ['type' => 'http', 'scheme' => 'ntlm'],
        ], [['windows' => []]]));
    }

    public function testDifferentScopeAlternativesShareTheSameCredentialComposition(): void
    {
        $class = $this->generate('Scopes', [
            'key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'],
            'oauth' => ['type' => 'oauth2', 'flows' => ['clientCredentials' => [
                'tokenUrl' => '/token', 'scopes' => ['read' => 'Read values', 'write' => 'Write values'],
            ]]],
        ], [['key' => [], 'oauth' => ['read']], ['key' => [], 'oauth' => ['write']]]);

        $this->assertSame(['key', 'oauth', 'keyAndOauth'], get_class_methods($class));
        $this->assertEquals(new TokenAuthenticator('access-token'), $class::oauth('access-token'));
    }

    public function testSchemeMethodsAndCredentialParametersHaveTheirOwnNamingRules(): void
    {
        $class = $this->generate('ReservedParameter', [
            'this' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'],
            'bearer' => ['type' => 'http', 'scheme' => 'bearer'],
        ], [['this' => [], 'bearer' => []]]);

        $method = new ReflectionMethod($class, 'bearerAndThis');
        $this->assertSame('thisValue', $method->getParameters()[1]->getName());
        $this->assertInstanceOf(MultiAuthenticator::class, $class::bearerAndThis($class::bearer('token'), $class::this('key')));
    }

    public function testHelperNameCollisionsDoNotOverwriteDifferentCredentials(): void
    {
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('Authentication helper [apiKey] conflicts');
        $this->generate('Collision', [
            'api-key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'],
            'api_key' => ['type' => 'apiKey', 'in' => 'query', 'name' => 'key'],
        ], [['api-key' => []], ['api_key' => []]]);
    }

    /**
     * Compile security and execute the generated factory without application services.
     */
    private function generate(string $name, array $schemes, array $requirements): ?string
    {
        $namespace = __NAMESPACE__ . '\\' . $name;
        $layout = $this->packageLayout($namespace);
        $this->writeDocument('api.json', [
            'openapi' => '3.1.0', 'info' => ['title' => 'Authentication', 'version' => '1'],
            'paths' => ['/value' => ['get' => ['operationId' => 'getValue', 'security' => $requirements,
                'responses' => ['204' => ['description' => 'No content']],
            ]]],
            'components' => ['securitySchemes' => $schemes],
        ]);
        $definition = SdkDefinition::make('api.json', $namespace)->freeze($layout->definition, $this->files);
        $model = (new ModelCompiler(new DocumentLoader($this->files, new YamlLoader)))->compile($definition, new TypeSelector($definition->types));
        $names = new NameResolver($definition->naming);
        $scalars = new ScalarConversionResolver;
        $classes = new SchemaClassRegistry($model, $names, $scalars, new ExtensionMerger);
        $context = new GenerationContext($model, $names, $classes, new PhpTypeResolver($model, $classes, $scalars));
        $artifact = (new AuthenticationGenerator($context))->generate();

        if ($artifact === null) {
            return null;
        }

        $code = (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact);
        $path = $this->tempDir . '/Authentication.php';
        $this->files->put($path, $code);
        require $path;

        return $artifact->className();
    }
}
