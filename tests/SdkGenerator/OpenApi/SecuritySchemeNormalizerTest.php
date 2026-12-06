<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Normalization\SecuritySchemeNormalizer;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_keys;

class SecuritySchemeNormalizerTest extends TestCase
{
    #[DataProvider('schemes')]
    public function testNormalizesSecuritySchemeTypes(string $version, array $definition, string $type, ?string $location, ?string $httpScheme): void
    {
        [$references, $target] = $this->source($version, $definition);
        $scheme = (new SecuritySchemeNormalizer)->normalize('service', $target, $references);

        $this->assertSame('service', $scheme->name);
        $this->assertSame($type, $scheme->type);
        $this->assertSame($location, $scheme->location);
        $this->assertSame($httpScheme, $scheme->httpScheme);
        $this->assertSame($definition['name'] ?? null, $scheme->parameter);
        $this->assertSame($definition['bearerFormat'] ?? null, $scheme->bearerFormat);
        $this->assertSame($definition['openIdConnectUrl'] ?? null, $scheme->openIdConnectUrl);
        $this->assertSame($target, $scheme->rawSource);
    }

    /**
     * Provide supported schemes across specification feature lines.
     */
    public static function schemes(): iterable
    {
        yield 'Swagger basic' => ['2.0', ['type' => 'basic'], 'http', null, 'basic'];
        yield 'header key' => ['2.0', ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Key'], 'apiKey', 'header', null];
        yield 'query key' => ['3.0.4', ['type' => 'apiKey', 'in' => 'query', 'name' => 'api.key'], 'apiKey', 'query', null];
        yield 'cookie key' => ['3.1.2', ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'session'], 'apiKey', 'cookie', null];
        yield 'bearer' => ['3.0.4', ['type' => 'http', 'scheme' => 'BeArEr', 'bearerFormat' => 'JWT'], 'http', null, 'bearer'];
        yield 'custom HTTP' => ['3.1.2', ['type' => 'http', 'scheme' => 'Custom'], 'http', null, 'custom'];
        yield 'mutual TLS' => ['3.1.2', ['type' => 'mutualTLS'], 'mutualTLS', null, null];
        yield 'OpenID metadata' => ['3.0.4', ['type' => 'openIdConnect', 'openIdConnectUrl' => '/.well-known/openid-configuration'], 'openIdConnect', null, null];
    }

    public function testOAuthPreservesAllFlowsScopeDescriptionsAndUnresolvedUrls(): void
    {
        [$references, $target] = $this->source('3.1.2', [
            'type' => 'oauth2',
            'x-provider' => ['audience' => 'service'],
            'flows' => [
                'authorizationCode' => [
                    'authorizationUrl' => '/oauth/authorize',
                    'tokenUrl' => '../token',
                    'refreshUrl' => 'https://tokens.example.com/refresh?audience=service',
                    'scopes' => ['write:items' => 'Write items', 'read:items' => 'Read items'],
                ],
                'clientCredentials' => ['tokenUrl' => '//tokens.example.com/token', 'scopes' => (object) []],
                'implicit' => ['authorizationUrl' => '?authorize', 'scopes' => (object) ['0' => 'Numeric scope']],
                'password' => ['tokenUrl' => 'token', 'scopes' => (object) []],
                'x-provider' => ['$ref' => 'not-a-reference.yaml'],
            ],
        ]);
        $scheme = (new SecuritySchemeNormalizer)->normalize('service', $target, $references);
        $flow = $scheme->flows['authorizationCode'];

        $this->assertSame(['authorizationCode', 'clientCredentials', 'implicit', 'password'], array_keys($scheme->flows));
        $this->assertSame('/oauth/authorize', $flow->authorizationUrl);
        $this->assertSame('../token', $flow->tokenUrl);
        $this->assertSame('https://tokens.example.com/refresh?audience=service', $flow->refreshUrl);
        $this->assertSame(['read:items' => 'Read items', 'write:items' => 'Write items'], $flow->scopes);
        $this->assertSame('/components/securitySchemes/service/flows/authorizationCode', $flow->rawSource->address->pointer);
        $this->assertNull($scheme->flows['implicit']->tokenUrl);
        $this->assertNull($scheme->flows['clientCredentials']->authorizationUrl);
        $this->assertSame('service', $scheme->declaration->node->get('x-provider')->get('audience')->value);
    }

    #[DataProvider('swaggerFlows')]
    public function testSwaggerFlowsNormalizeWithoutInventingRefreshMetadata(string $flow, string $name): void
    {
        [$references, $target] = $this->source('2.0', [
            'type' => 'oauth2', 'flow' => $flow,
            'authorizationUrl' => '/authorize', 'tokenUrl' => '/token',
            'scopes' => ['read' => 'Read'],
        ]);
        $scheme = (new SecuritySchemeNormalizer)->normalize('service', $target, $references);

        $this->assertSame([$name], array_keys($scheme->flows));
        $this->assertSame($name, $scheme->flows[$name]->name);
        $this->assertNull($scheme->flows[$name]->refreshUrl);
        $this->assertSame(['read' => 'Read'], $scheme->flows[$name]->scopes);
    }

    /**
     * Provide Swagger flow names and their version-neutral equivalents.
     */
    public static function swaggerFlows(): iterable
    {
        yield ['accessCode', 'authorizationCode'];
        yield ['application', 'clientCredentials'];
        yield ['implicit', 'implicit'];
        yield ['password', 'password'];
    }

    #[DataProvider('referenceVersions')]
    public function testReferencesKeepIdentityAndVersionSpecificDescriptionOverrides(string $version, string $expected): void
    {
        [$references, $target, $sources] = $this->source($version, [
            '$ref' => 'middle.yaml', 'description' => 'Outer', 'type' => 'ignored',
        ], [
            'middle.yaml' => "\$ref: final.yaml\ndescription: Middle\n",
            'final.yaml' => "type: http\nscheme: bearer\ndescription: Original\n",
        ]);
        $scheme = (new SecuritySchemeNormalizer)->normalize('service', $target, $references);

        $this->assertSame('http', $scheme->type);
        $this->assertSame($expected, $scheme->description);
        $this->assertSame('/components/securitySchemes/service', $scheme->rawSource->address->pointer);
        $this->assertSame($this->tempDir . '/final.yaml', $scheme->declaration->address->file);
        $this->assertCount(3, $sources->documents());
    }

    /**
     * Provide reference sibling behavior by version.
     */
    public static function referenceVersions(): iterable
    {
        yield ['3.0.4', 'Original'];
        yield ['3.1.2', 'Outer'];
    }

    public function testReferenceCyclesFailAtTheRepeatedDeclaration(): void
    {
        [$references, $target] = $this->source('3.1.2', ['$ref' => 'cycle.yaml'], [
            'cycle.yaml' => "\$ref: api.json#/components/securitySchemes/service\n",
        ]);
        $this->expectException(InvalidOpenApiException::class);
        $this->expectExceptionMessage('Cyclic security scheme reference');

        (new SecuritySchemeNormalizer)->normalize('service', $target, $references);
    }

    #[DataProvider('invalidSchemes')]
    public function testInvalidConsumedFieldsFailAtTheirPointers(string $version, mixed $definition, string $pointer, string $message): void
    {
        [$references, $target] = $this->source($version, $definition);

        try {
            (new SecuritySchemeNormalizer)->normalize('service', $target, $references);
        } catch (InvalidOpenApiException $exception) {
            $prefix = $version === '2.0' ? '/securityDefinitions/service' : '/components/securitySchemes/service';
            $this->assertSame($prefix . $pointer, $exception->location->pointer);
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }

        $this->fail('An invalid security scheme was accepted.');
    }

    /**
     * Provide consumed security shape, URL, and version errors.
     */
    public static function invalidSchemes(): iterable
    {
        yield ['3.1.2', false, '', 'must be an object'];
        yield ['3.1.2', (object) [], '/type', 'must be a string'];
        yield ['3.0.4', ['type' => 'mutualTLS'], '/type', 'Unsupported security scheme'];
        yield ['2.0', ['type' => 'apiKey', 'name' => 'session', 'in' => 'cookie'], '/in', 'Invalid API-key location'];
        yield ['3.1.2', ['type' => 'apiKey', 'name' => 'Bad Header', 'in' => 'header'], '/name', 'valid header or cookie'];
        yield ['3.1.2', ['type' => 'http', 'scheme' => 'Bad Scheme'], '/scheme', 'must be a token'];
        yield ['3.1.2', ['type' => 'oauth2'], '/flows', 'must declare a flows object'];
        yield ['3.1.2', ['type' => 'oauth2', 'flows' => []], '/flows', 'must be an object'];
        yield ['3.2.0', ['type' => 'oauth2', 'flows' => ['deviceAuthorization' => (object) []]], '/flows/deviceAuthorization', 'Unsupported OAuth flow'];
        yield ['3.1.2', ['type' => 'oauth2', 'flows' => ['clientCredentials' => ['tokenUrl' => 'token']]], '/flows/clientCredentials/scopes', 'must declare a scopes object'];
        yield ['3.1.2', ['type' => 'oauth2', 'flows' => ['clientCredentials' => ['tokenUrl' => 'token', 'scopes' => ['read' => null]]]], '/flows/clientCredentials/scopes/read', 'description must be a string'];
        yield ['3.1.2', ['type' => 'oauth2', 'flows' => ['authorizationCode' => ['tokenUrl' => 'token', 'scopes' => (object) []]]], '/flows/authorizationCode/authorizationUrl', 'must be a string'];
        yield ['3.1.2', ['type' => 'openIdConnect', 'openIdConnectUrl' => 'file:///etc/passwd'], '/openIdConnectUrl', 'must use HTTP or HTTPS'];
        yield ['3.1.2', ['type' => 'openIdConnect', 'openIdConnectUrl' => '/bad%GG'], '/openIdConnectUrl', 'valid URI escaping'];
        yield ['2.0', ['type' => 'oauth2', 'flow' => 'authorizationCode'], '/flow', 'Unsupported OAuth flow'];
    }

    /**
     * Load one named scheme alongside an intentionally unused invalid reference.
     */
    private function source(string $version, mixed $scheme, array $documents = []): array
    {
        $schemes = ['service' => $scheme, 'unused' => ['$ref' => 'missing.yaml']];
        $document = $version === '2.0'
            ? ['swagger' => $version, 'securityDefinitions' => $schemes]
            : ['openapi' => $version, 'components' => ['securitySchemes' => $schemes]];

        foreach ($documents as $name => $contents) {
            $this->files->put($this->tempDir . '/' . $name, $contents);
        }

        [$references, $sources] = $this->loadReferences($document);
        $entry = $references->entry();
        $target = $version === '2.0'
            ? $entry->get('securityDefinitions')->get('service')
            : $entry->get('components')->get('securitySchemes')->get('service');

        return [$references, $target, $sources];
    }
}
