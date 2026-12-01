<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Definition\Authentication;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\OAuthFlow;
use Hypervel\SdkGenerator\Definition\SourceConfiguration;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\AuthenticationSelector;
use Hypervel\SdkGenerator\OpenApi\Model\OAuthFlow as OAuthFlowModel;
use Hypervel\SdkGenerator\OpenApi\Model\OperationMetadata;
use Hypervel\SdkGenerator\OpenApi\Model\PathItem;
use Hypervel\SdkGenerator\OpenApi\Model\SecurityScheme;
use Hypervel\SdkGenerator\OpenApi\SourceAddress;
use Hypervel\SdkGenerator\OpenApi\SourceFiles;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AuthenticationSelectorTest extends TestCase
{
    public function testSourceQualifiedPoliciesWinAndOverriddenRulesStillCount(): void
    {
        $selector = $this->selector((new Authentication)
            ->operation('listItems', AuthRequirement::Optional)
            ->operation('listItems', AuthRequirement::Required, 'current')
            ->scheme('service', 'Service')->scheme('service', 'CurrentService', 'current')
            ->oauth('service', [OAuthFlow::AuthorizationCode])
            ->oauth('service', [OAuthFlow::ClientCredentials], 'current')
            ->clientCredentialsBasicAuth('service', 'current'));
        $scheme = $this->scheme();

        $this->assertSame(AuthRequirement::Required, $selector->operationRequirement($this->operation('current')));
        $this->assertSame(AuthRequirement::Optional, $selector->operationRequirement($this->operation('legacy')));
        $this->assertSame('CurrentService', $selector->schemeName($scheme, 'current'));
        $this->assertSame('Service', $selector->schemeName($scheme, 'legacy'));
        $this->assertSame([OAuthFlow::ClientCredentials], $flows = $selector->flows($scheme, 'current'));
        $this->assertTrue($selector->usesBasicClientCredentials($scheme, 'current', $flows));
        $this->assertSame([OAuthFlow::AuthorizationCode], $flows = $selector->flows($scheme, 'legacy'));
        $this->assertFalse($selector->usesBasicClientCredentials($scheme, 'legacy', $flows));
        $selector->validate();
    }

    public function testDefaultFlowsIncludeOnlySupportedDeclaredGrants(): void
    {
        $selector = $this->selector(new Authentication);
        $scheme = $this->scheme();

        $this->assertNull($selector->operationRequirement($this->operation('current')));
        $this->assertNull($selector->schemeName($scheme, 'current'));
        $this->assertSame([OAuthFlow::AuthorizationCode, OAuthFlow::ClientCredentials], $selector->flows($scheme, 'current'));
        $selector->validate();
    }

    public function testAcquisitionCanBeDisabledWithoutReplacingTheSourceModel(): void
    {
        $selector = $this->selector((new Authentication)->oauth('service', []));
        $scheme = $this->scheme();

        $this->assertSame([], $selector->flows($scheme, 'current'));
        $this->assertCount(3, $scheme->flows);
        $selector->validate();
    }

    public function testSelectingAnUndeclaredFlowFailsWithItsSource(): void
    {
        $selector = $this->selector((new Authentication)->oauth('service', [OAuthFlow::ClientCredentials]));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('OAuth flow [clientCredentials]');
        $this->expectExceptionMessage('not declared');

        $selector->flows($this->scheme(flows: ['authorizationCode']), 'current');
    }

    public function testOAuthPolicyCannotTargetAnApiKey(): void
    {
        $selector = $this->selector((new Authentication)->oauth('service', []));

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('targets a [apiKey] security scheme');

        $selector->flows($this->scheme('apiKey', []), 'current');
    }

    public function testOverlappingSourcePoliciesCannotEnableBasicAuthWithoutItsFlow(): void
    {
        $selector = $this->selector((new Authentication)
            ->clientCredentialsBasicAuth('service')
            ->oauth('service', [OAuthFlow::AuthorizationCode], 'current'));
        $scheme = $this->scheme();
        $flows = $selector->flows($scheme, 'current');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('requires a selected, declared client-credentials flow');

        $selector->usesBasicClientCredentials($scheme, 'current', $flows);
    }

    public function testBasicAuthenticationIsCheckedAfterTheScopedFlowOverride(): void
    {
        $selector = $this->selector((new Authentication)
            ->oauth('service', [OAuthFlow::AuthorizationCode])
            ->oauth('service', [OAuthFlow::ClientCredentials], 'current')
            ->clientCredentialsBasicAuth('service'));
        $scheme = $this->scheme();

        $this->assertTrue($selector->usesBasicClientCredentials($scheme, 'current', $selector->flows($scheme, 'current')));
        $selector->validate();
    }

    public function testBasicAuthenticationRequiresTheEffectiveClientCredentialsFlow(): void
    {
        $selector = $this->selector((new Authentication)
            ->oauth('service', [OAuthFlow::AuthorizationCode])
            ->clientCredentialsBasicAuth('service'));
        $scheme = $this->scheme();
        $flows = $selector->flows($scheme, 'current');

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage('requires a selected, declared client-credentials flow');

        $selector->usesBasicClientCredentials($scheme, 'current', $flows);
    }

    #[DataProvider('stalePolicies')]
    public function testUnmatchedPoliciesReportEligibleNames(Authentication $builder, string $message): void
    {
        $selector = $this->selector($builder);
        $scheme = $this->scheme();
        $selector->operationRequirement($this->operation('current'));
        $selector->schemeName($scheme, 'current');
        $flows = $selector->flows($scheme, 'current');
        $selector->usesBasicClientCredentials($scheme, 'current', $flows);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);
        $this->expectExceptionMessage('matches no eligible target');

        $selector->validate();
    }

    /**
     * Provide stale names and source qualifications for each policy category.
     */
    public static function stalePolicies(): iterable
    {
        yield [(new Authentication)->operation('listItem', AuthRequirement::Public), 'operation rule [listItem]'];
        yield [(new Authentication)->scheme('servic'), 'scheme rule [servic]'];
        yield [(new Authentication)->oauth('service', [], 'legacy'), 'for source [legacy]'];
        yield [(new Authentication)->clientCredentialsBasicAuth('servic'), 'authentication rule [servic]'];
    }

    /**
     * Freeze policy scopes without reading or writing source documents.
     */
    private function selector(Authentication $builder): AuthenticationSelector
    {
        $sources = [];

        foreach (['current', 'legacy'] as $source) {
            $sources[$source] = new SourceConfiguration(
                new SourcePointer(__DIR__ . '/sdk.php', $source, __DIR__ . '/api.json'),
                new SourceFiles(__DIR__),
                __DIR__,
                null,
                null,
                [],
                [],
            );
        }

        return new AuthenticationSelector($builder->freeze(__DIR__ . '/sdk.php', $sources));
    }

    /**
     * Build a normalized scheme with explicit acquisition-flow metadata.
     */
    private function scheme(string $type = 'oauth2', array $flows = ['authorizationCode', 'clientCredentials', 'implicit']): SecurityScheme
    {
        $target = $this->target();
        $models = [];

        foreach ($flows as $flow) {
            $models[$flow] = new OAuthFlowModel($flow, '/authorize', '/token', null, [], $target);
        }

        return new SecurityScheme('service', $type, null, null, null, null, null, $models, null, $target, $target);
    }

    /**
     * Build a selected operation in a source scope.
     */
    private function operation(string $source): OperationMetadata
    {
        $target = $this->target();

        return new OperationMetadata($source, '/items', 'GET', 'listItems', [], false, [], $target, $target, new PathItem($target, []));
    }

    /**
     * Give normalized fixtures a diagnostic source identity.
     */
    private function target(): SourceTarget
    {
        $location = new SourcePointer(__DIR__ . '/sdk.php', 'current', __DIR__ . '/api.json');

        return new SourceTarget(SourceNode::from((object) [], $location), new SourceAddress($location->file));
    }
}
