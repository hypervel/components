<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Oidc\ClaimResolver;
use Hypervel\Oidc\Client;
use Hypervel\Oidc\Contracts\OidcAuthenticatable;
use Hypervel\Oidc\Contracts\OidcSettingsResolver;
use Hypervel\Oidc\OidcSettings;
use Hypervel\Oidc\Token;
use Hypervel\Passport\Passport;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\TestWith;

use function array_keys;
use function array_unique;
use function array_values;
use function json_decode;

class ClaimResolverTest extends TestCase
{
    use VerifiesDoubles;

    public function testParsesRecognizedQualifiersAndIgnoresUnknownMembers(): void
    {
        $resolver = $this->resolver();
        $this->assertSame([
            'id_token' => ['name' => ['essential' => true]],
            'userinfo' => ['email' => [], 'address' => ['value_json' => '{"country":"US"}']],
        ], $resolver->parse('{"unknown":false,"id_token":{"name":{"essential":true,"custom":42}},"userinfo":{"email":null,"address":{"value":{"country":"US"}}}}'));
    }

    #[TestWith(['[]'])]
    #[TestWith(['{"userinfo":[]}'])]
    #[TestWith(['{"id_token":{"name":"Taylor"}}'])]
    #[TestWith(['{"id_token":{"name":{"essential":"yes"}}}'])]
    #[TestWith(['{"userinfo":{"email":{"values":{}}}}'])]
    #[TestWith(['{'])]
    public function testRejectsInvalidClaimsShapes(string $encoded): void
    {
        $this->expectException(OAuthServerException::class);
        $this->resolver()->parse($encoded);
    }

    public function testCombinesScopesAndExplicitClaimsWithoutLosingConstraints(): void
    {
        $resolver = $this->resolver();
        $explicit = $resolver->parse('{"userinfo":{"email":{"value":"taylor@example.com"}},"id_token":{"name":null}}');
        $requested = $resolver->requested(['openid', 'email'], $explicit, new Client);
        $this->assertSame(['value_json' => '"taylor@example.com"'], $requested['userinfo']['email']);
        $this->assertSame(['email', 'email_verified', 'name'], array_values(array_unique([
            ...array_keys($requested['userinfo']), ...array_keys($requested['id_token']),
        ])));

        $client = new Client(['scopes' => ['openid', 'email']]);
        $this->assertSame([], $resolver->requested(['email'], $explicit, $client)['id_token']);
    }

    public function testClientClaimLimitsFollowPassportsInheritedScopePolicy(): void
    {
        $resolver = $this->resolver(['openid' => [], 'profile:extended' => ['name']]);
        $client = new Client(['scopes' => ['profile']]);
        $explicit = $resolver->parse(null);

        Passport::$withInheritedScopes = false;
        $this->assertSame([], $resolver->requested(['profile:extended'], $explicit, $client)['userinfo']);
        Passport::$withInheritedScopes = true;
        $this->assertArrayHasKey('name', $resolver->requested(['profile:extended'], $explicit, $client)['userinfo']);
        $this->assertSame([], $resolver->requested(['openid'], $explicit, $client)['userinfo'] ?? []);
    }

    public function testReleaseCannotRestoreDeniedClaimsOrOverwriteProtocolClaims(): void
    {
        $resolver = $this->resolver(['openid' => ['sub'], 'profile' => ['name', 'client_id', 'scopes'], 'email' => ['email']]);
        $token = new Token([
            'scopes' => ['openid', 'profile', 'email'],
            'oidc' => [
                'claims' => ['id_token' => ['name' => [], 'sub' => [], 'client_id' => [], 'scopes' => []]],
                'approved_claims' => ['name', 'sub', 'client_id', 'scopes'],
            ],
        ]);
        $user = Double::for(OidcAuthenticatable::class)->strict();
        $user->expects('getOidcClaims')->times(2)->with(Argument::same($token))->returns([
            'name' => 'Taylor', 'email' => 'private@example.com', 'password' => 'secret', 'sub' => 'forged',
            'client_id' => 'forged', 'scopes' => ['*'],
        ]);
        $this->assertSame(['name' => 'Taylor'], $resolver->resolve($user, $token, new Client, 'userinfo'));
        $this->assertSame(['name' => 'Taylor'], $resolver->resolve($user, $token, new Client, 'id_token'));
    }

    public function testNarrowedScopesAndCurrentReleasePolicyRemoveProfileData(): void
    {
        $token = new Token([
            'scopes' => ['openid'],
            'oidc' => ['claims' => [], 'approved_claims' => ['email']],
        ]);
        $user = Double::for(OidcAuthenticatable::class)->strict();
        $user->expects('getOidcClaims')->never();
        $this->assertSame([], $this->resolver()->resolve($user, $token, new Client, 'userinfo'));

        $token->scopes = ['openid', 'email'];
        $this->assertSame([], $this->resolver(['openid' => []])->resolve($user, $token, new Client, 'userinfo'));
    }

    public function testUnmatchedEssentialProfileClaimIsOmittedWithoutFailing(): void
    {
        $token = new Token([
            'scopes' => ['openid', 'email'],
            'oidc' => [
                'claims' => ['userinfo' => ['email' => ['essential' => true, 'value_json' => '"requested@example.com"']]],
                'approved_claims' => ['email'],
            ],
        ]);
        $user = Double::for(OidcAuthenticatable::class)->strict();
        $user->expects('getOidcClaims')->returns(['email' => 'actual@example.com']);
        $this->assertSame([], $this->resolver()->resolve($user, $token, new Client, 'userinfo'));
    }

    public function testClaimValuesPreserveTypesAndIgnoreObjectMemberOrder(): void
    {
        $resolver = $this->resolver();
        $this->assertFalse($resolver->matches('1', ['value_json' => '1']));
        $this->assertTrue($resolver->matches(1, ['values_json' => '[2,1.0]']));
        $this->assertTrue($resolver->matches(['country' => 'US', 'locality' => 'Boston'], [
            'value_json' => '{"locality":"Boston","country":"US"}',
        ]));
        $this->assertFalse($resolver->matches(['country' => 'US'], ['value_json' => '{"country":"CA"}']));
    }

    #[TestWith(['{}', '[]', false])]
    #[TestWith(['[]', '{}', false])]
    #[TestWith(['{"0":"read"}', '["read"]', false])]
    #[TestWith(['{"nested":{}}', '{"nested":[]}', false])]
    #[TestWith(['{"nested":{}}', '{"nested":{}}', true])]
    #[TestWith(['["read","write"]', '["write","read"]', false])]
    public function testRequestedJsonTypesSurviveCredentialStorage(string $requested, string $actual, bool $matches): void
    {
        $resolver = $this->resolver();
        $claims = $resolver->parse('{"userinfo":{"custom":{"value":' . $requested . '}}}');
        $token = new Token(['oidc' => ['claims' => $claims]]);
        $restored = new Token;
        $restored->setRawAttributes($token->getAttributes());

        $this->assertSame($matches, $resolver->matches(json_decode($actual), $restored->oidc['claims']['userinfo']['custom']));
    }

    public function testJsonSerializableClaimsMatchTheirEmittedValue(): void
    {
        $this->assertTrue($this->resolver()->matches(collect(['country' => 'US']), ['value_json' => '{"country":"US"}']));
    }

    /**
     * Create a resolver with a known claim catalog.
     */
    protected function resolver(array $scopeClaims = ['openid' => [], 'profile' => ['name'], 'email' => ['email', 'email_verified']]): ClaimResolver
    {
        $settings = Double::for(OidcSettingsResolver::class)->strict();
        $settings->allows('resolve')->returns(new OidcSettings(300, $scopeClaims, null));

        return new ClaimResolver($settings);
    }
}
