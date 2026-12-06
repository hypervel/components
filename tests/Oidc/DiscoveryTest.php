<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Http\Middleware\TrustProxies;
use Hypervel\Passport\Passport;
use Hypervel\Routing\Router;
use Hypervel\Tests\Oidc\Fixtures\FeatureTestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function str_repeat;

class DiscoveryTest extends FeatureTestCase
{
    #[TestWith(['https://issuer.example', '/.well-known/openid-configuration'])]
    #[TestWith(['https://issuer.example/accounts/acme', '/accounts/acme/.well-known/openid-configuration'])]
    public function testDiscoveryUsesTheCanonicalIssuerAndPassportsSharedEndpoints(string $issuer, string $path): void
    {
        $this->app->make(Repository::class)->set('passport.issuer', $issuer);
        $response = $this->getJson('https://issuer.example' . $path)->assertOk();
        $response->assertJsonPath('issuer', $issuer)
            ->assertJsonPath('authorization_endpoint', 'https://issuer.example/oauth/authorize')
            ->assertJsonPath('token_endpoint', 'https://issuer.example/oauth/token')
            ->assertJsonPath('jwks_uri', 'https://issuer.example/oauth/jwks')
            ->assertJsonPath('userinfo_endpoint', 'https://issuer.example/oidc/userinfo')
            ->assertJsonPath('end_session_endpoint', 'https://issuer.example/oidc/logout')
            ->assertJsonPath('backchannel_logout_supported', true)
            ->assertJsonPath('backchannel_logout_session_supported', true)
            ->assertJsonPath('id_token_signing_alg_values_supported', ['RS256'])
            ->assertJsonPath('subject_types_supported', ['public'])
            ->assertJsonPath('claims_parameter_supported', true)
            ->assertJsonPath('request_parameter_supported', false);
        $this->assertContains('openid', $response->json('scopes_supported'));
        $this->assertNotEmpty($response->headers->get('ETag'));
        $this->assertStringContainsString('max-age=0', $response->headers->get('Cache-Control'));
        $this->withHeader('If-None-Match', $response->headers->get('ETag'))->getJson('https://issuer.example' . $path)->assertStatus(304);
        $this->flushHeaders();
        $this->getJson('https://other.example' . $path)->assertNotFound();
        $this->getJson('https://issuer.example/wrong/.well-known/openid-configuration')->assertNotFound();
    }

    public function testPairwiseSupportIsAdvertisedOnlyWithADurableSecret(): void
    {
        $this->app->make(Repository::class)->set('oidc.pairwise_secret', str_repeat('s', 32));
        $this->getJson('https://issuer.example/.well-known/openid-configuration')->assertOk()
            ->assertJsonPath('subject_types_supported', ['public', 'pairwise']);
    }

    public function testDiscoveryIncludesTheTrustedProxyPrefixInTheIssuerPath(): void
    {
        config(['passport.issuer' => 'https://issuer.example/gateway']);
        TrustProxies::at('*');
        $this->withHeaders([
            'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'issuer.example', 'X-Forwarded-Prefix' => '/gateway',
        ])->getJson('http://internal/.well-known/openid-configuration')->assertOk()
            ->assertJsonPath('issuer', 'https://issuer.example/gateway')
            ->assertJsonPath('userinfo_endpoint', 'https://issuer.example/gateway/oidc/userinfo');
    }

    public function testARegistrationRouteAloneDoesNotAdvertiseOidcRegistration(): void
    {
        $this->app->make(Router::class)->post('/mcp/register', static fn (): array => [])->name('passport.clients.register');
        $this->getJson('https://issuer.example/.well-known/openid-configuration')->assertOk()
            ->assertJsonMissingPath('registration_endpoint');
        Passport::enableDynamicClientRegistration();
        $this->getJson('https://issuer.example/.well-known/openid-configuration')->assertOk()
            ->assertJsonPath('registration_endpoint', 'https://issuer.example/mcp/register');
    }
}
