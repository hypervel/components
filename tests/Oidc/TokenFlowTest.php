<?php

declare(strict_types=1);

namespace Hypervel\Tests\Oidc;

use Hypervel\Oidc\ClientSession;
use Hypervel\Passport\Bridge\ParsedKey;
use Hypervel\Passport\Bridge\RsaSigner;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Database\Factories\ClientFactory;
use Hypervel\Passport\Events\AuthorizationApproved;
use Hypervel\Passport\Http\RequestParameters;
use Hypervel\Passport\Passport;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Str;
use Hypervel\Tests\Oidc\Fixtures\FeatureTestCase;
use Hypervel\Tests\Oidc\Fixtures\SigningKey;
use Hypervel\Tests\Oidc\Fixtures\User;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Builder;
use Lcobucci\JWT\Token\Parser;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_replace;
use function base64_encode;
use function hash;
use function http_build_query;
use function parse_str;
use function parse_url;
use function rtrim;
use function strtr;

class TokenFlowTest extends FeatureTestCase
{
    #[TestWith([[]])]
    #[TestWith([['redirect_uri' => '']])]
    public function testIdentityRequestsRequireAnExplicitRedirectUriEvenWithOneRegisteredCallback(array $parameters): void
    {
        $client = ClientFactory::new()->create();
        $this->assertCount(1, $client->redirect_uris);
        $response = $this->get('/oauth/authorize?' . http_build_query($parameters + [
            'client_id' => $client->id, 'response_type' => 'code', 'scope' => 'openid', 'state' => 'original-state',
        ]))->assertRedirect();

        $location = $response->headers->get('Location');
        $this->assertStringStartsWith($client->redirect_uris[0] . '?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $error);
        $this->assertSame('invalid_request', $error['error']);
        $this->assertSame('original-state', $error['state']);
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCodeAndDeviceGrantsIssueIdentityAndPreserveItAcrossOfflineRefresh(bool $device): void
    {
        $client = $device ? ClientFactory::new()->asDeviceCodeClient()->create() : ClientFactory::new()->create();
        $clientId = 'https://app.example/client.json';
        Passport::resolveClientsUsing(static fn (string $id) => $id === $clientId ? $client : null);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $this->actingAs($user, 'web');
        $exchange = $this->approve($client, $device, $clientId);
        $this->assertSame($device ? 0 : 1, ClientSession::count());
        $response = $this->post('/oauth/token', $exchange)->assertOk()->json();
        $parser = new Parser(new JoseEncoder);
        $identity = $parser->parse($response['id_token']);
        $this->assertTrue((new RsaSigner)->verify($identity->signature()->hash(), $identity->payload(), ParsedKey::fromPublicKey(SigningKey::get()->getPublicKey())));
        $this->assertSame('https://issuer.example', $identity->claims()->get('iss'));
        $this->assertSame([$clientId], $identity->claims()->get('aud'));
        $this->assertSame($clientId, $parser->parse($response['access_token'])->claims()->get('client_id'));
        $this->assertSame($user->getOidcSubject('users'), $identity->claims()->get('sub'));
        $this->assertSame($device ? null : 'exact nonce ', $identity->claims()->get('nonce'));
        $this->assertSame(! $device, $identity->claims()->has('sid'));
        $this->assertSame($device ? null : 'Taylor', $identity->claims()->get('name'));
        $this->assertSame('Bearer', $response['token_type']);
        $this->assertSame('openid profile offline_access', $response['scope']);
        $this->assertArrayHasKey('refresh_token', $response);

        $this->withToken($response['access_token']);
        $userInfo = ($device ? $this->postJson('/oidc/userinfo') : $this->getJson('/oidc/userinfo'))->assertOk();
        $userInfo->assertJsonPath('sub', $identity->claims()->get('sub'))->assertJsonPath('name', 'Taylor');
        $userInfo->assertJsonMissingPath('email');
        $this->assertStringContainsString('no-store', $userInfo->headers->get('Cache-Control'));

        ClientSession::query()->delete();
        $refreshed = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'refresh_token' => $response['refresh_token'],
        ])->assertOk()->json();
        $refreshedIdentity = $parser->parse($refreshed['id_token']);
        $this->assertSame([$clientId], $refreshedIdentity->claims()->get('aud'));
        $this->assertSame($client->id, $parser->parse($refreshed['access_token'])->claims()->get('client_id'));
        $this->assertSame($identity->claims()->get('sub'), $refreshedIdentity->claims()->get('sub'));
        $this->assertFalse($refreshedIdentity->claims()->has('nonce'));
        $this->assertSame(0, ClientSession::count());
        $this->assertSame(2, Passport::token()->newQuery()->count());

        $user->delete();
        $this->withToken($refreshed['access_token'])->getJson('/oidc/userinfo')
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    }

    public function testDeviceApprovalWithoutOpenidIssuesOrdinaryOAuthCredentials(): void
    {
        $client = ClientFactory::new()->asDeviceCodeClient()->create();
        $clientId = 'https://app.example/device.json';
        Passport::resolveClientsUsing(static fn (string $id) => $id === $clientId ? $client : null);
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');
        $credentials = ['client_id' => $clientId, 'client_secret' => $client->plainSecret];

        $code = $this->post('/oauth/device/code', [...$credentials, 'scope' => 'openid offline_access'])->assertOk()->json();
        $decision = $this->get('/oauth/device/authorize?' . http_build_query(['user_code' => $code['user_code']]))->assertOk()->json('authToken');
        $this->post('/oauth/device/authorize', ['auth_token' => $decision, 'scopes' => ['offline_access']])->assertRedirect();
        $response = $this->post('/oauth/token', [...$credentials, 'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code', 'device_code' => $code['device_code']])->assertOk();

        $this->assertArrayHasKey('refresh_token', $response->json());
        $this->assertArrayNotHasKey('id_token', $response->json());
        $this->assertNull(Passport::token()->newQuery()->sole()->oidc);
    }

    public function testFirstApprovalKeepsTheStatelessIdentifierAsTheAudience(): void
    {
        $clients = $this->app->make(ClientRepository::class);
        $identifier = $clients->createStatelessAuthorizationCodeGrantClient('App', ['https://rp.example/callback']);
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');

        $exchange = $this->approve($clients->findActive($identifier), false, $identifier);
        $response = $this->post('/oauth/token', $exchange)->assertOk();
        $parser = new Parser(new JoseEncoder);

        $this->assertSame([$identifier], $parser->parse($response->json('id_token'))->claims()->get('aud'));
        $this->assertSame($identifier, ClientSession::query()->sole()->audience);
    }

    #[TestWith(['iss', 'https://previous.example'])]
    #[TestWith(['aud', 'other-client'])]
    public function testUserInfoRequiresTheStoredIdentityToMatchTheIssuerAndClient(string $claim, string $value): void
    {
        $client = ClientFactory::new()->create();
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');
        $response = $this->post('/oauth/token', $this->approve($client, false))->assertOk();

        $token = Passport::token()->newQuery()->sole();
        $token->forceFill(['oidc' => array_replace($token->getAttribute('oidc'), [$claim => $value])])->save();
        $this->withToken($response->json('access_token'))->getJson('/oidc/userinfo')
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    }

    public function testEndedBrowserParticipationRejectsCodeRedemptionWithoutIssuingCredentials(): void
    {
        $client = ClientFactory::new()->create();
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');
        $exchange = $this->approve($client, false);
        ClientSession::query()->delete();
        $this->post('/oauth/token', $exchange)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, Passport::token()->newQuery()->count());
        $this->assertSame(0, Passport::refreshToken()->newQuery()->count());
        $this->assertFalse(Passport::authCode()->newQuery()->firstOrFail()->revoked);
    }

    public function testUserInfoDoesNotAcceptBrowserAuthenticationOrAnOpenidMachineToken(): void
    {
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');
        $missing = $this->getJson('/oidc/userinfo')->assertUnauthorized()->assertJsonMissingPath('error');
        $this->assertSame('Bearer', $missing->headers->get('WWW-Authenticate'));
        $client = ClientFactory::new()->asClientCredentials()->create();
        $response = $this->post('/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'scope' => 'openid',
        ])->assertOk()->json();
        $this->assertArrayNotHasKey('id_token', $response);
        $bodyToken = $this->post('/oidc/userinfo', ['access_token' => $response['access_token']])
            ->assertUnauthorized()->assertJsonMissingPath('error');
        $this->assertSame('Bearer', $bodyToken->headers->get('WWW-Authenticate'));
        $this->withToken($response['access_token'])->getJson('/oidc/userinfo')
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    }

    public function testRememberedConsentDoesNotApproveOfflineAccessForANewGrant(): void
    {
        $client = ClientFactory::new()->create();
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');
        $this->post('/oauth/token', $this->approve($client, false))->assertOk()->assertJsonStructure(['refresh_token']);
        $authorization = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $client->id, 'redirect_uri' => $client->redirect_uris[0],
            'response_type' => 'code', 'scope' => 'openid profile offline_access',
        ]))->assertRedirect();
        parse_str(parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client->id, 'client_secret' => $client->plainSecret,
            'redirect_uri' => $client->redirect_uris[0], 'code' => $parameters['code'],
        ])->assertOk()->assertJsonStructure(['id_token'])->assertJsonMissingPath('refresh_token');
    }

    public function testFinalizationFailureRollsBackParticipationAndAuthorization(): void
    {
        $client = ClientFactory::new()->create();
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');
        $authToken = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $client->id, 'redirect_uri' => $client->redirect_uris[0], 'response_type' => 'code', 'scope' => 'openid',
        ]))->assertOk()->json('authToken');
        $failure = new RuntimeException('Application approval failed.');
        Event::listen(AuthorizationApproved::class, function () use ($failure): void {
            $this->assertSame(1, ClientSession::count());

            throw $failure;
        });
        $this->withoutExceptionHandling();

        try {
            $this->post('/oauth/authorize/consent', ['auth_token' => $authToken]);
            $this->fail('Approval failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(0, ClientSession::count());
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
        $this->assertSame(0, Passport::consent()->newQuery()->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testUserInfoEnforcesResourceAudienceAndProofBinding(bool $dpop): void
    {
        config(['passport.dpop.enabled' => $dpop, 'passport.replay.store' => 'database']);
        Passport::tokensCanAccess(['https://issuer.example/oidc/userinfo' => 'Your profile', 'https://api.example' => 'Application API']);
        $this->actingAs(User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']), 'web');
        $client = ClientFactory::new()->create();
        $parameters = [
            'client_id' => $client->id, 'redirect_uri' => $client->redirect_uris[0],
            'response_type' => 'code', 'scope' => 'openid profile',
            'claims' => '{"userinfo":{"name":null}}', 'resource' => ['https://api.example'],
        ];
        $rejected = $this->get('https://issuer.example/oauth/authorize?' . RequestParameters::toQuery($parameters))->assertRedirect();
        parse_str(parse_url($rejected->headers->get('Location'), PHP_URL_QUERY), $error);
        $this->assertSame('invalid_target', $error['error']);

        $parameters['resource'][] = 'https://issuer.example/oidc/userinfo';
        $authToken = $this->get('https://issuer.example/oauth/authorize?' . RequestParameters::toQuery($parameters))->assertOk()->json('authToken');
        $approval = $this->post('https://issuer.example/oauth/authorize/consent', ['auth_token' => $authToken])->assertRedirect();
        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $approved);
        $token = $this->call('POST', 'https://issuer.example/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client->id, 'client_secret' => $client->plainSecret,
            'redirect_uri' => $client->redirect_uris[0], 'code' => $approved['code'],
            'resource' => 'https://issuer.example/oidc/userinfo',
        ], server: $dpop ? ['HTTP_DPOP' => $this->proof('/oauth/token', 'POST')] : [])->assertOk()->json();
        $this->assertSame($dpop ? 'DPoP' : 'Bearer', $token['token_type']);

        $this->withToken($token['access_token'], $token['token_type']);

        if ($dpop) {
            $this->getJson('https://issuer.example/oidc/userinfo')->assertUnauthorized();
            $this->withHeader('DPoP', $this->proof('/oidc/userinfo', 'GET', $token['access_token']));
        }

        $this->getJson('https://issuer.example/oidc/userinfo')->assertOk()->assertJsonPath('name', 'Taylor');
        $this->flushHeaders();

        // An API-only token is still an identity grant, but it cannot be presented at UserInfo.
        $parameters['claims'] = '{"id_token":{"name":null}}';
        $parameters['resource'] = ['https://api.example'];
        $parameters['prompt'] = 'consent';
        $authToken = $this->get('https://issuer.example/oauth/authorize?' . RequestParameters::toQuery($parameters))->assertOk()->json('authToken');
        $approval = $this->post('https://issuer.example/oauth/authorize/consent', ['auth_token' => $authToken])->assertRedirect();
        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $approved);
        $apiToken = $this->post('https://issuer.example/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client->id, 'client_secret' => $client->plainSecret,
            'redirect_uri' => $client->redirect_uris[0], 'code' => $approved['code'],
        ])->assertOk()->json('access_token');
        $this->withToken($apiToken)->getJson('https://issuer.example/oidc/userinfo')
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    }

    protected function proof(string $path, string $method, ?string $accessToken = null): string
    {
        $key = SigningKey::get();
        $builder = Builder::new(new JoseEncoder, ChainedFormatter::withUnixTimestampDates())
            ->withHeader('typ', 'dpop+jwt')
            ->withHeader('jwk', ParsedKey::fromPublicKey($key->getPublicKey())->getJwk())
            ->identifiedBy(Str::random(32))->issuedAt(Date::now()->toImmutable())
            ->withClaim('htm', $method)->withClaim('htu', 'https://issuer.example' . $path);

        if ($accessToken !== null) {
            $builder = $builder->withClaim('ath', rtrim(strtr(base64_encode(hash('sha256', $accessToken, true)), '+/', '-_'), '='));
        }

        return $builder->getToken(new RsaSigner, $key)->toString();
    }

    protected function approve(Client $client, bool $device, ?string $clientId = null): array
    {
        $credentials = ['client_id' => $clientId ?? $client->id, 'client_secret' => $client->plainSecret];

        if ($device) {
            $code = $this->post('/oauth/device/code', [...$credentials, 'scope' => 'openid profile offline_access'])->assertOk()->json();
            $authToken = $this->get('/oauth/device/authorize?' . http_build_query([
                'user_code' => $code['user_code'], 'nonce' => 'untrusted-browser-nonce',
                'claims' => '{"id_token":{"name":null}}',
            ]))->assertOk()->json('authToken');
            $this->post('/oauth/device/authorize', ['auth_token' => $authToken])->assertRedirect();

            return [...$credentials, 'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code', 'device_code' => $code['device_code']];
        }

        $verifier = Str::random(64);
        $authToken = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $credentials['client_id'], 'redirect_uri' => $client->redirect_uris[0],
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'response_type' => 'code', 'scope' => 'openid profile offline_access', 'nonce' => 'exact nonce ',
            'claims' => '{"id_token":{"name":null}}',
        ]))->assertOk()->json('authToken');
        $approval = $this->post('/oauth/authorize/consent', ['auth_token' => $authToken])->assertRedirect();
        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $parameters);

        return [...$credentials, 'grant_type' => 'authorization_code', 'redirect_uri' => $client->redirect_uris[0], 'code' => $parameters['code'], 'code_verifier' => $verifier];
    }
}
