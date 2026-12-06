<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Feature;

use Firebase\JWT\JWT;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Passport\ApiTokenCookieFactory;
use Hypervel\Passport\Bridge\ParsedKey;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientMetadataValidator;
use Hypervel\Passport\Database\Factories\ClientFactory;
use Hypervel\Passport\Database\Factories\SigningKeyFactory;
use Hypervel\Passport\Events\ClientMetadataValidated;
use Hypervel\Passport\Exceptions\InvalidClientMetadataException;
use Hypervel\Passport\Http\Controllers\ClientRegistrationController;
use Hypervel\Passport\Passport;
use Hypervel\Passport\RemoteDocumentFetcher;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Facades\URL;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Concerns\WithHypervelMigrations;
use Hypervel\Tests\Passport\Fixtures\UserFactory;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;

use function json_encode;
use function random_bytes;
use function str_replace;
use function time;

class ClientRegistrationTest extends PassportTestCase
{
    use VerifiesDoubles;
    use WithHypervelMigrations;

    protected bool $registrationEnabled = true;

    /**
     * Enable registration before Passport builds its routes.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        if ($this->registrationEnabled) {
            Passport::enableDynamicClientRegistration();
        }
        $app->make('config')->set('passport.registration.scopes', ['read']);
    }

    /**
     * Restore the default disabled registration setting.
     */
    protected function disableRegistration(Application $app): void
    {
        $this->registrationEnabled = false;
    }

    /**
     * Register ordinary and explicit provisioning scopes.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Passport::tokensCan(['read' => 'Read', 'write' => 'Write', 'passport:register' => 'Register clients']);
    }

    #[DefineEnvironment('disableRegistration')]
    public function testRegistrationIsDisabledWithoutOptIn(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => ['https://client.example/callback']])->assertNotFound();
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnonymousRegistrationReturnsEffectiveMetadataAndOnlyTheNewSecret(bool $timestamps): void
    {
        Client::creating(static function (Client $client) use ($timestamps): void {
            $client->timestamps = $timestamps;
        });
        $key = ParsedKey::fromPublicKey((new SigningKeyFactory)->definition()['public_key'])->getJwk();
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Calendar', 'redirect_uris' => ['https://client.example/callback'], 'scope' => 'read',
            'owner_id' => 123, 'provider' => 'staff', 'secret' => 'injected', 'unknown' => 'ignored',
            'third_party' => false,
            'jwks' => ['keys' => [$key]],
            'require_pushed_authorization_requests' => true,
        ])->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('token_endpoint_auth_method', 'client_secret_basic')
            ->assertJsonPath('require_pushed_authorization_requests', true)
            ->assertJsonPath('grant_types', ['authorization_code'])
            ->assertJsonPath('response_types', ['code'])
            ->assertJsonPath('client_secret_expires_at', 0)
            ->assertJsonPath('dpop_bound_access_tokens', false)
            ->assertJsonMissingPath('jwks')->assertJsonMissingPath('jwks_uri')->assertJsonMissingPath('token_endpoint_auth_signing_alg')
            ->assertJsonMissingPath('owner_id')->assertJsonMissingPath('provider')->assertJsonMissingPath('secret')
            ->assertJsonMissingPath('unknown')->assertJsonMissingPath('third_party');
        $client = Client::findOrFail($response->json('client_id'));

        $this->assertSame('Calendar', $client->name);
        $this->assertSame(['read'], $client->scopes);
        $this->assertNull($client->owner_id);
        $this->assertNull($client->provider);
        $this->assertNull($client->jwks);
        $this->assertTrue($client->third_party);
        $this->assertTrue($client->require_pushed_authorization_requests);
        $this->assertFalse($client->firstParty());
        $this->assertTrue($client->secretMatches($response->json('client_secret')));
        $this->assertNotSame($response->json('client_secret'), $client->secret);
        $this->assertNull($client->plainSecret);
        $this->assertIsInt($response->json('client_id_issued_at'));
    }

    #[TestWith(['none'])]
    #[TestWith(['private_key_jwt'])]
    public function testOpenRegistrationSupportsPublicAndAsymmetricClientsWithoutGeneratingSecrets(string $method): void
    {
        config(['passport.issuer' => 'https://issuer.example']);
        $metadata = ['redirect_uris' => ['https://client.example/callback'], 'token_endpoint_auth_method' => $method];

        if ($method === 'private_key_jwt') {
            $key = ParsedKey::fromPublicKey((new SigningKeyFactory)->definition()['public_key'])->getJwk();
            $metadata['jwks'] = ['keys' => [$key]];
        }

        $response = $this->postJson('/oauth/register', $metadata)->assertCreated()
            ->assertJsonPath('scope', 'read')
            ->assertJsonMissingPath('client_secret')->assertJsonMissingPath('client_secret_expires_at');
        $client = Client::findOrFail($response->json('client_id'));
        $this->assertNull($client->secret);
        $this->assertSame(['read'], $client->scopes);
        $this->assertSame($method === 'private_key_jwt', $client->confidential());
    }

    public function testCompleteMetadataUpdatesReplaceTheAuthenticationKeySource(): void
    {
        config(['passport.issuer' => 'https://issuer.example', 'passport.replay.store' => 'database']);
        $material = (new SigningKeyFactory)->definition();
        $key = ParsedKey::fromPublicKey($material['public_key'])->getJwk();
        $documents = Double::for(RemoteDocumentFetcher::class)->strict();
        $documents->allows('fetch')->with('https://keys.example/jwks')->returns(['keys' => [[...$key, 'kid' => 'remote']]]);
        $this->app->instance(RemoteDocumentFetcher::class, $documents);
        $validator = $this->app->make(ClientMetadataValidator::class);
        $client = ClientFactory::new()->asClientCredentials()->create(['secret' => null]);
        $update = function (array $metadata) use ($validator, $client): void {
            $validated = $validator->validate($metadata + ['grant_types' => ['client_credentials']], $client);
            $client->forceFill(Arr::except($validated, ['client_name', 'scope', 'response_types']))->save();
            $client->refresh();
        };
        $authenticate = function (string $kid) use ($client, $material) {
            return $this->post('/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
                'client_assertion' => JWT::encode([
                    'iss' => $client->id, 'sub' => $client->id, 'aud' => 'https://issuer.example',
                    'jti' => Str::random(40), 'exp' => time() + 120,
                ], $material['private_key'], 'RS256', $kid),
            ]);
        };

        $update(['token_endpoint_auth_method' => 'private_key_jwt', 'jwks' => ['keys' => [[...$key, 'kid' => 'inline']]]]);
        $authenticate('inline')->assertOk();
        $update(['token_endpoint_auth_method' => 'private_key_jwt', 'jwks_uri' => 'https://keys.example/jwks']);
        $this->assertNull($client->jwks);
        $authenticate('remote')->assertOk();
        $authenticate('inline')->assertUnauthorized()->assertJsonPath('error', 'invalid_client');

        $update([
            'token_endpoint_auth_method' => 'client_secret_post',
            'jwks_uri' => 'https://keys.example/jwks',
            'token_endpoint_auth_signing_alg' => 'RS256',
        ]);
        $this->assertNull($client->jwks);
        $this->assertNull($client->jwks_uri);
        $this->assertNull($client->token_endpoint_auth_signing_alg);
        $client->forceFill(['secret' => 'replacement-secret'])->save();
        $this->post('/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => $client->id, 'client_secret' => 'replacement-secret',
        ])->assertOk();
        $authenticate('remote')->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    }

    public function testUnsupportedInlineKeysAreRejectedBeforeSavingWithAClearDescription(): void
    {
        config(['passport.issuer' => 'https://issuer.example']);
        $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://client.example/callback'],
            'token_endpoint_auth_method' => 'private_key_jwt',
            'jwks' => ['keys' => [[
                'kty' => 'RSA', 'e' => 'AQAB',
                'n' => JWT::urlsafeB64Encode("\x80" . random_bytes(511) . "\x01"),
            ]]],
        ])->assertBadRequest()->assertExactJson([
            'error' => 'invalid_client_metadata',
            'error_description' => 'RSA keys must be between 2048 and 4096 bits.',
        ]);
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    public function testInlineKeyMetadataWithAnOverflowingJsonNumberIsRejected(): void
    {
        config(['passport.issuer' => 'https://issuer.example']);
        $key = ParsedKey::fromPublicKey((new SigningKeyFactory)->definition()['public_key'])->getJwk();
        $metadata = json_encode([
            'redirect_uris' => ['https://client.example/callback'],
            'token_endpoint_auth_method' => 'private_key_jwt',
            'jwks' => ['keys' => [$key]],
        ], JSON_THROW_ON_ERROR);
        $metadata = str_replace('"keys":', '"extension":1e999,"keys":', $metadata);

        $this->call('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: $metadata)
            ->assertBadRequest()->assertJsonPath('error', 'invalid_client_metadata');
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    #[TestWith(['grant_types', ['client_credentials']])]
    #[TestWith(['grant_types', ['urn:ietf:params:oauth:grant-type:device_code']])]
    #[TestWith(['scope', 'write'])]
    #[TestWith(['scope', 'passport:register'])]
    #[TestWith(['scope', '*'])]
    public function testAnonymousRegistrationCannotGrantPrivilegedScopesOrGrants(string $name, mixed $value): void
    {
        $this->postJson('/oauth/register', [
            'redirect_uris' => ['https://client.example/callback'], $name => $value,
        ])->assertBadRequest()->assertJsonPath('error', 'invalid_client_metadata');
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testBrowserAuthenticationDoesNotGrantProvisioningAuthority(bool $cookie): void
    {
        $user = UserFactory::new()->create();

        if ($cookie) {
            Passport::withoutCookieEncryption();
            $token = app(ApiTokenCookieFactory::class)->make($user->id, 'csrf', 'passport');
            $this->withCredentials()->withUnencryptedCookie(Passport::cookie(), $token->getValue())
                ->withHeader('X-CSRF-TOKEN', 'csrf');
        } else {
            $this->actingAs($user, 'web');
        }

        $this->postJson('/oauth/register', ['grant_types' => ['client_credentials']])
            ->assertBadRequest()->assertJsonPath('error', 'invalid_client_metadata');
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    #[TestWith([[42, 'https://client.example/callback']])]
    #[TestWith([['https://client.example/callback', 42]])]
    public function testRegistrationRejectsNonStringRedirectMembers(array $redirects): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => $redirects])
            ->assertBadRequest()->assertJsonPath('error', 'invalid_client_metadata');
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    #[TestWith(['{"redirect_uris":', 'application/json'])]
    #[TestWith(['[]', 'application/json'])]
    #[TestWith(['"metadata"', 'application/json'])]
    #[TestWith(['redirect_uris[]=https://client.example/callback', 'application/x-www-form-urlencoded'])]
    public function testRegistrationRequiresAJsonObject(string $body, string $contentType): void
    {
        $this->call('POST', '/oauth/register', server: ['CONTENT_TYPE' => $contentType], content: $body)
            ->assertBadRequest()->assertJsonPath('error', 'invalid_client_metadata');
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    public function testWildcardOnlyTokensDoNotGrantProvisioningAuthority(): void
    {
        $token = $this->machineToken('*');
        $this->withToken($token)->postJson('/oauth/register', ['grant_types' => ['client_credentials']])
            ->assertForbidden()->assertJsonPath('error', 'insufficient_scope')
            ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="passport:register"');
        $this->assertDatabaseCount('oauth_clients', 1);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testProvisioningTokensMustIncludeTheRegistrationAudience(bool $allowed): void
    {
        $resource = $allowed ? route('passport.clients.register') : 'https://other.example/api';
        Passport::tokensCanAccess([$resource => 'Resource']);
        $client = ClientFactory::new()->asClientCredentials()->create();
        $token = $this->post('/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'scope' => 'passport:register', 'resource' => $resource,
        ])->assertOk()->json('access_token');

        $response = $this->withToken($token)->postJson('/oauth/register', ['grant_types' => ['client_credentials']]);

        if ($allowed) {
            $response->assertCreated();
        } else {
            $response->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
        }

        $this->assertDatabaseCount('oauth_clients', $allowed ? 2 : 1);
    }

    #[TestWith([null, true])]
    #[TestWith(['http://localhost/custom/register', true])]
    #[TestWith(['http://localhost/oauth/register', false])]
    #[TestWith(['https://localhost/custom/register', true, true])]
    public function testApplicationMountedRegistrationUsesItsActualAudience(?string $resource, bool $allowed, bool $forceHttps = false): void
    {
        if ($forceHttps) {
            URL::forceHttps();
        }

        Route::post('/custom/register', [ClientRegistrationController::class, 'store'])->name('custom.register');
        Passport::tokensCanAccess([
            'http://localhost/custom/register' => 'Custom registration',
            'http://localhost/oauth/register' => 'Default registration',
            'https://localhost/custom/register' => 'HTTPS registration',
        ]);
        $client = ClientFactory::new()->asClientCredentials()->create();
        $parameters = [
            'grant_type' => 'client_credentials', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'scope' => 'passport:register',
        ];

        if ($resource !== null) {
            $parameters['resource'] = $resource;
        }

        $token = $this->post('/oauth/token', $parameters)->assertOk()->json('access_token');
        $response = $this->withToken($token)->postJson('/custom/register', ['grant_types' => ['client_credentials']]);

        if ($allowed) {
            $response->assertCreated();
        } else {
            $response->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
        }

        $this->assertDatabaseCount('oauth_clients', $allowed ? 2 : 1);
    }

    public function testClientTestingHelperCanAuthorizeRegistration(): void
    {
        Passport::actingAsClient(ClientFactory::new()->asClientCredentials()->create(), ['passport:register']);

        $this->withToken('test-token')->postJson('/oauth/register', ['grant_types' => ['client_credentials']])
            ->assertCreated();
        $this->assertDatabaseCount('oauth_clients', 2);
    }

    #[TestWith(['Bearer invalid', 'invalid_token'])]
    #[TestWith(['Basic Y2xpZW50OnNlY3JldA==', null])]
    public function testInvalidProvisioningCredentialsReturnBearerChallenges(string $authorization, ?string $error): void
    {
        $response = $this->withHeader('Authorization', $authorization)->postJson('/oauth/register', [
            'redirect_uris' => ['https://client.example/callback'],
        ])->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('WWW-Authenticate', $error === null ? 'Bearer' : 'Bearer error="invalid_token"');

        if ($error === null) {
            $response->assertJsonMissingPath('error');
        } else {
            $response->assertJsonPath('error', $error);
        }

        $this->assertDatabaseCount('oauth_clients', 0);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testProvisioningTokensRequireAnActiveAllowedClient(bool $deniedByPolicy): void
    {
        $token = $this->machineToken('passport:register');

        if ($deniedByPolicy) {
            Passport::authenticateClientsUsing(static fn (Client $client): bool => false);
        } else {
            Client::sole()->revoke();
        }

        $this->withToken($token)->postJson('/oauth/register', ['grant_types' => ['client_credentials']])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_token')
            ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
        $this->assertDatabaseCount('oauth_clients', 1);
    }

    public function testMachineProvisioningCreatesAnUnownedClientAndHonorsItsAuthenticationMethod(): void
    {
        $token = $this->machineToken('passport:register');
        $response = $this->withToken($token)->postJson('/oauth/register', [
            'client_name' => 'Worker', 'grant_types' => ['client_credentials'], 'scope' => 'read',
            'token_endpoint_auth_method' => 'client_secret_post',
        ])->assertCreated();
        $client = Client::findOrFail($response->json('client_id'));
        $this->assertNull($client->owner_id);

        $this->assertTrue($client->third_party);
        $this->assertFalse($client->firstParty());

        $this->withoutToken()->post('/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => $client->getKey(),
            'client_secret' => $response->json('client_secret'), 'scope' => 'read',
        ])->assertOk()->assertJsonPath('scope', 'read');

        $this->withBasicAuth($client->getKey(), $response->json('client_secret'))->post('/oauth/token', [
            'grant_type' => 'client_credentials', 'scope' => 'read',
        ])->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    }

    public function testUserProvisioningUsesTheTokensOwnerAndRejectsADeletedOwner(): void
    {
        Passport::useClientModel(GuardedRegistrationClient::class);
        ClientFactory::new()->asPersonalAccessTokenClient()->create();
        $owner = UserFactory::new()->create();
        $token = $owner->createToken('registration', ['passport:register'])->accessToken;
        $response = $this->withToken($token)->postJson('/oauth/register', [
            'grant_types' => ['client_credentials'], 'owner_id' => 999,
        ])->assertCreated();
        $client = Client::findOrFail($response->json('client_id'));
        $this->assertTrue($client->owner->is($owner));
        $this->assertTrue($client->third_party);
        $this->assertFalse($client->firstParty());

        $owner->delete();
        $this->postJson('/oauth/register', ['grant_types' => ['client_credentials']])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_token')
            ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
        $this->assertDatabaseCount('oauth_clients', 2);
    }

    public function testExtensionsArePersistedAndReturnedAndMayRejectMetadata(): void
    {
        Schema::table('oauth_clients', static fn (Blueprint $table) => $table->string('display_color')->nullable());
        Client::creating(static function (Client $client): void {
            $client->name = 'Normalized client';
            $client->display_color = 'BLUE';
        });
        Event::listen(ClientMetadataValidated::class, static function (ClientMetadataValidated $event): void {
            if (($event->submitted['display_color'] ?? null) !== 'blue') {
                throw InvalidClientMetadataException::invalidClientMetadata('The display color must be blue.');
            }

            $event->extensions['display_color'] = 'blue';
        });

        try {
            $response = $this->postJson('/oauth/register', [
                'redirect_uris' => ['https://client.example/callback'], 'display_color' => 'blue',
            ])->assertCreated()->assertJsonPath('display_color', 'BLUE')->assertJsonPath('client_name', 'Normalized client');
            $this->assertDatabaseHas('oauth_clients', ['id' => $response->json('client_id'), 'display_color' => 'BLUE', 'name' => 'Normalized client']);
            $this->postJson('/oauth/register', [
                'redirect_uris' => ['https://client.example/callback'], 'display_color' => 'red',
            ])->assertBadRequest()->assertJsonPath('error', 'invalid_client_metadata');
            $this->assertDatabaseCount('oauth_clients', 1);
        } finally {
            Schema::table('oauth_clients', static fn (Blueprint $table) => $table->dropColumn('display_color'));
        }
    }

    /**
     * Issue a real client-credentials token for provisioning tests.
     */
    protected function machineToken(string $scope): string
    {
        $client = ClientFactory::new()->asClientCredentials()->create();

        return $this->post('/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => $client->getKey(),
            'client_secret' => $client->plainSecret, 'scope' => $scope,
        ])->assertOk()->json('access_token');
    }
}

class GuardedRegistrationClient extends Client
{
    protected array $guarded = ['*'];
}
