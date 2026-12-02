<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Definition;

use Hypervel\SdkGenerator\Definition\Authentication;
use Hypervel\SdkGenerator\Definition\AuthRequirement;
use Hypervel\SdkGenerator\Definition\OAuthFlow;
use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AuthenticationTest extends TestCase
{
    public function testDefaultsPreserveSourceSecurityAndDeclaredFlows(): void
    {
        $configuration = (new Authentication)->freeze('/sdk/sdk.php', []);

        $this->assertNull($configuration->defaultRequirement);
        $this->assertSame([], $configuration->operations);
        $this->assertSame([], $configuration->schemes);
        $this->assertSame([], $configuration->oauthFlows);
        $this->assertSame([], $configuration->basicClientCredentials);
    }

    public function testFreezeSnapshotsPoliciesAndFlowLists(): void
    {
        $flow = OAuthFlow::ClientCredentials;
        $builder = (new Authentication)
            ->defaultRequirement(AuthRequirement::Required)
            ->operation('health', AuthRequirement::Public)
            ->operation('profile', AuthRequirement::Optional)
            ->scheme('service', 'Service')
            ->oauth('service', [&$flow, OAuthFlow::AuthorizationCode, OAuthFlow::ClientCredentials])
            ->clientCredentialsBasicAuth('service');

        $configuration = $builder->freeze('/sdk/sdk.php', []);
        $flow = OAuthFlow::AuthorizationCode;
        $builder->defaultRequirement(AuthRequirement::Public)->operation('other', AuthRequirement::Required);

        $this->assertSame(AuthRequirement::Required, $configuration->defaultRequirement);
        $this->assertSame([
            ['operation' => 'health', 'requirement' => AuthRequirement::Public, 'source' => null],
            ['operation' => 'profile', 'requirement' => AuthRequirement::Optional, 'source' => null],
        ], $configuration->operations);
        $this->assertSame([['scheme' => 'service', 'name' => 'Service', 'source' => null]], $configuration->schemes);
        $this->assertSame([
            ['scheme' => 'service', 'flows' => [OAuthFlow::AuthorizationCode, OAuthFlow::ClientCredentials], 'source' => null],
        ], $configuration->oauthFlows);
        $this->assertSame([['scheme' => 'service', 'source' => null]], $configuration->basicClientCredentials);
    }

    public function testEmptyFlowSelectionOmitsAcquisitionWithoutChangingAuthentication(): void
    {
        $configuration = (new Authentication)->oauth('service', [])->freeze('/sdk/sdk.php', []);

        $this->assertNull($configuration->defaultRequirement);
        $this->assertSame([], $configuration->oauthFlows[0]['flows']);
    }

    #[DataProvider('invalidPolicies')]
    public function testInvalidPolicyFailsBeforeReadingSources(Authentication $builder, string $message): void
    {
        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage($message);

        $builder->freeze('/sdk/sdk.php', []);
    }

    /**
     * Provide invalid names, registrations, and flow values.
     */
    public static function invalidPolicies(): array
    {
        return [
            'unknown source' => [(new Authentication)->scheme('service', source: 'missing'), 'source [missing]'],
            'invalid helper' => [(new Authentication)->scheme('service', 'Not-Valid'), 'Invalid authentication helper'],
            'reserved helper' => [(new Authentication)->scheme('service', '__cLaSs__'), 'Invalid authentication helper'],
            'duplicate operation' => [(new Authentication)->operation('get', AuthRequirement::Public)->operation('get', AuthRequirement::Required), 'Duplicate operation'],
            'duplicate scheme' => [(new Authentication)->scheme('service')->scheme('service', 'Other'), 'Duplicate scheme'],
            'duplicate flows' => [(new Authentication)->oauth('service', [])->oauth('service', [OAuthFlow::ClientCredentials]), 'Duplicate OAuth flow'],
            'duplicate basic auth' => [(new Authentication)->clientCredentialsBasicAuth('service')->clientCredentialsBasicAuth('service'), 'Duplicate client-credentials'],
            'non-list flows' => [(new Authentication)->oauth('service', ['flow' => OAuthFlow::ClientCredentials]), 'must be a list'],
            'invalid flow' => [(new Authentication)->oauth('service', ['password']), 'must use OAuthFlow'],
        ];
    }
}
