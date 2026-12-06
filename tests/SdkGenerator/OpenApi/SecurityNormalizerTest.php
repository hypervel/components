<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\OpenApi;

use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Exceptions\InvalidOpenApiException;
use Hypervel\SdkGenerator\OpenApi\Normalization\OperationDiscovery;
use Hypervel\SdkGenerator\OpenApi\Normalization\SecurityNormalizer;
use Hypervel\SdkGenerator\OpenApi\Normalization\SecuritySchemeNormalizer;
use Hypervel\Tests\SdkGenerator\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_key_exists;
use function array_keys;

class SecurityNormalizerTest extends TestCase
{
    public function testPreservesAndOrAlternativesAndScopesWithoutSelectingCredentials(): void
    {
        [$normalizer, $operations] = $this->source([
            'security' => [['bearer' => ['operator'], 'key' => []], ['oauth' => ['read:items']]],
            'paths' => ['/items' => ['get' => (object) [], 'post' => (object) []]],
        ]);
        $requirements = $normalizer->forOperation($operations[0]);

        $this->assertSame(AuthRequirement::Required, $requirements->requirement);
        $this->assertSame([
            ['bearer' => ['operator'], 'key' => []],
            ['oauth' => ['read:items']],
        ], $requirements->alternatives);
        $this->assertSame('/security', $requirements->rawSource->address->pointer);
        $this->assertSame($requirements, $normalizer->forOperation($operations[1]));
        $this->assertSame(['bearer', 'key', 'oauth'], array_keys($normalizer->schemes()));
        $this->assertSame($normalizer->scheme('oauth'), $normalizer->scheme('oauth'));
    }

    public function testHelperLookupDistinguishesMissingDeclarationsFromBrokenOnes(): void
    {
        [$normalizer] = $this->source([]);

        $this->assertNull($normalizer->findScheme('missing'));
        $this->assertSame([], $normalizer->schemes());
        $this->assertSame($normalizer->scheme('key'), $normalizer->findScheme('key'));
        $this->expectException(InvalidOpenApiException::class);
        $normalizer->findScheme('unused');
    }

    #[DataProvider('roleVersions')]
    public function testNonOAuthRolesRemainMetadataAcrossVersions(string $version): void
    {
        $schemes = [
            'basic' => $version === '2.0' ? ['type' => 'basic'] : ['type' => 'http', 'scheme' => 'basic'],
            'key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Key'],
        ];
        $document = $version === '2.0'
            ? ['swagger' => $version, 'securityDefinitions' => $schemes]
            : ['openapi' => $version, 'components' => ['securitySchemes' => $schemes]];
        $alternatives = [['basic' => ['operator'], 'key' => ['read:items']], ['key' => ['administrator']]];
        [$normalizer, $operations] = $this->source($document + [
            'security' => $alternatives,
            'paths' => ['/items' => [
                'get' => (object) [],
                'post' => ['security' => [(object) [], ['key' => ['write:items']]]],
            ]],
        ]);

        $required = $normalizer->forOperation($operations[0]);
        $optional = $normalizer->forOperation($operations[1]);

        $this->assertSame(AuthRequirement::Required, $required->requirement);
        $this->assertSame($alternatives, $required->alternatives);
        $this->assertSame(AuthRequirement::Optional, $optional->requirement);
        $this->assertSame([[], ['key' => ['write:items']]], $optional->alternatives);
        $this->assertSame('basic', $normalizer->scheme('basic')->httpScheme);
        $this->assertSame('apiKey', $normalizer->scheme('key')->type);
    }

    /**
     * Supply supported feature lines for permission metadata.
     */
    public static function roleVersions(): iterable
    {
        yield ['2.0'];
        yield ['3.0.4'];
        yield ['3.1.2'];
        yield ['3.2.0'];
    }

    public function testExplicitPublicAndOptionalSecurityDoNotInheritRootRequirements(): void
    {
        [$normalizer, $operations] = $this->source([
            'security' => [['bearer' => []]],
            'paths' => ['/items' => [
                'get' => ['security' => []],
                'post' => ['security' => [(object) [], ['key' => []]]],
            ]],
        ]);

        $public = $normalizer->forOperation($operations[0]);
        $optional = $normalizer->forOperation($operations[1]);

        $this->assertSame(AuthRequirement::Public, $public->requirement);
        $this->assertSame([], $public->alternatives);
        $this->assertSame(AuthRequirement::Optional, $optional->requirement);
        $this->assertSame([[], ['key' => []]], $optional->alternatives);
        $this->assertSame(['key'], array_keys($normalizer->schemes()));
    }

    public function testPolicyOverridesKeepSourceAlternativesAndExplicitOperationPrecedence(): void
    {
        [$normalizer, $operations] = $this->source([
            'paths' => ['/items' => ['get' => (object) [], 'post' => ['security' => []]]],
        ]);

        $required = $normalizer->forOperation($operations[0], defaultRequirement: AuthRequirement::Required);
        $public = $normalizer->forOperation($operations[1], defaultRequirement: AuthRequirement::Required);
        $optional = $normalizer->forOperation($operations[1], operationRequirement: AuthRequirement::Optional);

        $this->assertSame(AuthRequirement::Required, $required->requirement);
        $this->assertSame([], $required->alternatives);
        $this->assertNull($required->rawSource);
        $this->assertSame(AuthRequirement::Public, $public->requirement);
        $this->assertSame(AuthRequirement::Optional, $optional->requirement);
        $this->assertSame([], $normalizer->schemes());
    }

    public function testSplitOperationsResolveSchemeNamesFromTheEntryDocument(): void
    {
        $this->files->put($this->tempDir . '/operation.yaml', "operationId: listItems\nsecurity:\n  - key: []\n");
        [$normalizer, $operations, $sources] = $this->source([
            'security' => [['missing' => []]],
            'paths' => ['/items' => ['get' => ['$ref' => 'operation.yaml']]],
        ]);

        $requirements = $normalizer->forOperation($operations[0]);

        $this->assertSame([['key' => []]], $requirements->alternatives);
        $this->assertSame($this->tempDir . '/operation.yaml', $requirements->rawSource->address->file);
        $this->assertSame($this->tempDir . '/api.json', $normalizer->scheme('key')->declaration->address->file);
        $this->assertCount(2, $sources->documents());
    }

    public function testAnExplicitHelperCanLoadAnOtherwiseUnusedDeclaredScheme(): void
    {
        [$normalizer, $operations] = $this->source([]);
        $this->assertSame(AuthRequirement::Public, $normalizer->forOperation($operations[0])->requirement);
        $this->assertSame([], $normalizer->schemes());

        $this->assertSame('oauth2', $normalizer->scheme('oauth')->type);
        $this->assertSame(['oauth'], array_keys($normalizer->schemes()));
    }

    public function testSwaggerUsesItsSecurityDefinitionsRegistry(): void
    {
        [$normalizer, $operations] = $this->source([
            'swagger' => '2.0',
            'security' => [['basic' => []]],
            'securityDefinitions' => ['basic' => ['type' => 'basic']],
        ]);

        $this->assertSame(AuthRequirement::Required, $normalizer->forOperation($operations[0])->requirement);
        $this->assertSame('basic', $normalizer->scheme('basic')->httpScheme);
    }

    #[DataProvider('invalidRequirements')]
    public function testInvalidRequirementsHaveSourceLocatedErrors(array $document, string $pointer, string $message): void
    {
        [$normalizer, $operations] = $this->source($document);

        try {
            $normalizer->forOperation($operations[0]);
        } catch (InvalidOpenApiException $exception) {
            $this->assertSame($pointer, $exception->location->pointer);
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }

        $this->fail('An invalid security requirement was accepted.');
    }

    /**
     * Provide malformed requirements and unsupported scheme references.
     */
    public static function invalidRequirements(): iterable
    {
        yield [['security' => (object) []], '/security', 'must be an array'];
        yield [['security' => [[]]], '/security/0', 'must be an object'];
        yield [['security' => [['key' => 'read']]], '/security/0/key', 'array of strings'];
        yield [['security' => [['oauth' => [123]]]], '/security/0/oauth/0', 'must be a string'];
        yield [['security' => [['missing' => []]]], '/security/0/missing', 'not declared in the entry'];
        yield [['openapi' => '3.2.0', 'security' => [['./security.yaml#/key' => []]]], '/security/0/.~1security.yaml#~1key', 'URI-keyed security requirements'];
        yield [['components' => false, 'security' => [['key' => []]]], '/components', 'Components must be an object'];
        yield [['components' => ['securitySchemes' => []], 'security' => [['key' => []]]], '/components/securitySchemes', 'Security schemes must be an object'];
    }

    /**
     * Load selected operations with ordinary schemes and an unused broken reference.
     */
    private function source(array $document): array
    {
        if (! array_key_exists('swagger', $document)) {
            $document += ['openapi' => '3.1.2'];
        }

        $document += [
            'paths' => ['/items' => ['get' => (object) []]],
        ];

        if (! array_key_exists('swagger', $document)) {
            $document += ['components' => ['securitySchemes' => [
                'key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Key'],
                'bearer' => ['type' => 'http', 'scheme' => 'bearer'],
                'oauth' => ['type' => 'oauth2', 'flows' => ['clientCredentials' => ['tokenUrl' => '/token', 'scopes' => ['read:items' => 'Read items']]]],
                'unused' => ['$ref' => 'missing.yaml'],
            ]]];
        }
        [$references, $sources] = $this->loadReferences($document);
        $normalizer = new SecurityNormalizer($references, new SecuritySchemeNormalizer);

        return [$normalizer, (new OperationDiscovery)->discover($references), $sources];
    }
}
