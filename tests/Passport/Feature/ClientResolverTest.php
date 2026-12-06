<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Feature;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Http\Request;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Database\Factories\ClientFactory;
use Hypervel\Passport\Passport;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Once;
use Hypervel\Support\Str;
use Hypervel\Testbench\Concerns\WithHypervelMigrations;
use Hypervel\Tests\Passport\Fixtures\UserFactory;

use function base64_encode;
use function hash;
use function http_build_query;
use function is_null;
use function parse_str;
use function parse_url;
use function rtrim;
use function strtr;

class ClientResolverTest extends PassportTestCase
{
    use WithHypervelMigrations;

    private const string CLIENT_URL = 'https://client.example.com/oauth/metadata.json';

    protected function setUp(): void
    {
        parent::setUp();

        Passport::tokensCan(['read' => 'Read']);
        Passport::authorizationView(fn ($params) => $params);
    }

    public function testUrlClientIdCanBeResolvedThroughTheAuthorizationCodeFlow(): void
    {
        $client = ClientFactory::new()->asPublic()->create();
        $resolved = [];

        Passport::resolveClientsUsing(function (string|int $id) use ($client, &$resolved): ?Client {
            $resolved[] = $id;

            return $id === self::CLIENT_URL ? Passport::client()->newQuery()->find($client->getKey()) : null;
        });

        $user = UserFactory::new()->create();
        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, $client->redirect_uris[0], $user);

        $this->assertSame($client->getKey(), Passport::authCode()->newQuery()->sole()->client_id);

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertOk()->json();

        $this->assertSame($client->getKey(), Passport::token()->newQuery()->sole()->client_id);

        Route::get('/foo', fn (Request $request) => [
            'token' => $request->user()->currentAccessToken()->toArray(),
            'client' => $request->user()->currentAccessToken()->client->getKey(),
        ])->middleware('auth:passport');

        Once::flush();
        $resolved = [];

        $this->withToken($tokens['access_token'])->getJson('/foo')
            ->assertOk()
            ->assertJsonPath('token.oauth_client_id', $client->getKey())
            ->assertJsonPath('token.oauth_user_id', (string) $user->getKey())
            ->assertJsonPath('client', $client->getKey());

        $this->assertSame([], $resolved);

        $refreshed = $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => self::CLIENT_URL,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertOk()->json();

        $this->assertArrayHasKey('access_token', $refreshed);
        $this->assertSame([$client->getKey()], Passport::token()->newQuery()->where('revoked', false)->pluck('client_id')->all());
    }

    public function testRefreshTokenIsRejectedForAUrlResolvingToAnotherClient(): void
    {
        $client = ClientFactory::new()->asPublic()->create();
        $other = ClientFactory::new()->asPublic()->create();

        Passport::resolveClientsUsing(fn (string|int $id): ?Client => match ($id) {
            self::CLIENT_URL => Passport::client()->newQuery()->find($client->getKey()),
            'https://other.example.com/metadata.json' => Passport::client()->newQuery()->find($other->getKey()),
            default => null,
        });

        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, $client->redirect_uris[0], UserFactory::new()->create());

        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertOk()->json();

        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => 'https://other.example.com/metadata.json',
            'refresh_token' => $tokens['refresh_token'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function testUnsavedClientIsOnlyPersistedWhenAUserApproves(): void
    {
        $this->resolveUnsavedClient();

        $query = http_build_query([
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => 'https://client.example.com/callback',
            'response_type' => 'code',
            'scope' => 'read',
            'code_challenge' => Str::random(43),
            'code_challenge_method' => 'S256',
        ]);

        Route::get('/login', fn () => 'login')->name('login');

        $response = $this->get('/oauth/authorize?' . $query)->assertRedirect();
        $this->get($response->headers->get('Location'))->assertRedirect('/login');
        $this->assertSame(0, Passport::client()->newQuery()->count());

        $user = UserFactory::new()->create();
        $this->actingAs($user, 'web');

        $authToken = $this->get('/oauth/authorize?' . $query)->assertOk()->json('authToken');
        $this->assertSame(0, Passport::client()->newQuery()->count());

        $this->delete('/oauth/authorize/consent', ['auth_token' => $authToken])->assertRedirect();
        $this->assertSame(0, Passport::client()->newQuery()->count());

        Once::flush();
        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, 'https://client.example.com/callback', $user);

        $client = Passport::client()->newQuery()->sole();
        $this->assertSame(self::CLIENT_URL, $client->name);
        $this->assertSame($client->getKey(), Passport::authCode()->newQuery()->sole()->client_id);

        Once::flush();
        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertOk()->json();

        $this->assertSame($client->getKey(), Passport::token()->newQuery()->sole()->client_id);

        Route::get('/foo', fn (Request $request) => $request->user()->currentAccessToken()->toArray())->middleware('auth:passport');

        Once::flush();
        $this->withToken($tokens['access_token'])->getJson('/foo')
            ->assertOk()
            ->assertJsonPath('oauth_client_id', $client->getKey());

        Once::flush();
        $this->authorize(self::CLIENT_URL, 'https://client.example.com/callback', UserFactory::new()->create());
        $this->assertSame(1, Passport::client()->newQuery()->count());
    }

    public function testUnsavedClientCannotUseOtherGrants(): void
    {
        $this->resolveUnsavedClient([
            'secret' => 'secret',
            'grant_types' => ['authorization_code', 'implicit', 'password', 'urn:ietf:params:oauth:grant-type:device_code'],
        ]);

        $this->post('/oauth/device/code', ['client_id' => self::CLIENT_URL])
            ->assertStatus(400)->assertJsonPath('error', 'unauthorized_client');

        $this->assertSame(0, Passport::client()->newQuery()->count());

        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, 'https://client.example.com/callback', UserFactory::new()->create());

        $client = Passport::client()->newQuery()->sole();

        $this->assertSame(['authorization_code', 'refresh_token'], $client->grant_types);
        $this->assertFalse($client->confidential());
        $this->assertNull($client->provider);

        Once::flush();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertOk();
    }

    public function testUnsavedClientIsThirdParty(): void
    {
        $this->resolveUnsavedClient();

        $repository = $this->app->make(ClientRepository::class);

        $this->assertFalse($repository->find(self::CLIENT_URL)->firstParty());

        $this->authorize(self::CLIENT_URL, 'https://client.example.com/callback', UserFactory::new()->create());

        $this->assertFalse(Passport::client()->newQuery()->sole()->firstParty());
    }

    public function testRepeatedApprovalsUseOneStoredRegistration(): void
    {
        $this->resolveUnsavedClient(fresh: true);

        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, 'https://client.example.com/callback', UserFactory::new()->create());

        Once::flush();
        $this->authorize(self::CLIENT_URL, 'https://client.example.com/callback', UserFactory::new()->create());

        $client = Passport::client()->newQuery()->sole();
        $this->assertTrue($client->stateless());

        Once::flush();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertOk();

        $this->assertSame([$client->getKey()], Passport::token()->newQuery()->pluck('client_id')->all());
    }

    public function testResolverReceivesTheStoredClient(): void
    {
        $received = [];

        Passport::resolveClientsUsing(function (string $id, ?Client $stored) use (&$received): ?Client {
            $received[] = $stored?->getKey();

            return $stored ?? Passport::client()->forceFill([
                'name' => $id,
                'redirect_uris' => ['https://client.example.com/callback'],
            ]);
        });

        $this->authorize(self::CLIENT_URL, 'https://client.example.com/callback', UserFactory::new()->create());

        $client = Passport::client()->newQuery()->sole();

        Once::flush();
        $received = [];

        Passport::resolveClientsUsing(function (string $id, ?Client $stored) use (&$received): ?Client {
            $received[] = $stored?->getKey();

            return tap($stored)->forceFill(['revoked' => true])->save() ? $stored : null;
        });

        $this->assertNull($this->app->make(ClientRepository::class)->findActive(self::CLIENT_URL));
        $this->assertSame([$client->getKey()], $received);
        $this->assertTrue($client->fresh()->revoked);
    }

    public function testDeletedResolvedClientNeedsFreshApproval(): void
    {
        $this->resolveUnsavedClient(fresh: true);
        $user = UserFactory::new()->create();
        [$code, $verifier, $redirect] = $this->authorize(self::CLIENT_URL, 'https://client.example.com/callback', $user);

        $client = Passport::client()->newQuery()->sole();
        $client->delete();

        $this->authorize(self::CLIENT_URL, $redirect, $user);
        $this->assertNotSame($client->getKey(), Passport::client()->newQuery()->sole()->getKey());
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertBadRequest()->assertJsonPath('error', 'invalid_request')
            ->assertJsonPath('hint', 'Authorization code was not issued to this client');
    }

    public function testCodeIsNotIssuedWhenTheRedirectUriIsNoLongerRegistered(): void
    {
        $this->resolveUnsavedClient(fresh: true);

        $this->actingAs(UserFactory::new()->create(), 'web');

        $authToken = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => 'https://client.example.com/callback',
            'response_type' => 'code',
            'code_challenge' => Str::random(43),
            'code_challenge_method' => 'S256',
        ]))->assertOk()->json('authToken');

        Once::flush();
        $this->resolveUnsavedClient(['redirect_uris' => ['https://client.example.com/other']], fresh: true);

        $this->post('/oauth/authorize/consent', ['auth_token' => $authToken])
            ->assertStatus(401)
            ->assertJsonPath('error', 'access_denied');

        $this->assertSame(0, Passport::authCode()->newQuery()->count());
        $this->assertSame(0, Passport::client()->newQuery()->count());
    }

    public function testCodeIsNotIssuedToAnUnregisteredDefaultRedirectUri(): void
    {
        $this->resolveUnsavedClient(fresh: true);

        $this->actingAs(UserFactory::new()->create(), 'web');

        $authToken = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => self::CLIENT_URL,
            'response_type' => 'code',
            'code_challenge' => Str::random(43),
            'code_challenge_method' => 'S256',
        ]))->assertOk()->json('authToken');

        Once::flush();
        $this->resolveUnsavedClient(['redirect_uris' => ['https://client.example.com/other']], fresh: true);

        $this->post('/oauth/authorize/consent', ['auth_token' => $authToken])
            ->assertStatus(401)
            ->assertJsonPath('error', 'access_denied');

        $this->assertSame(0, Passport::authCode()->newQuery()->count());
        $this->assertSame(0, Passport::client()->newQuery()->count());
    }

    public function testUnsavedClientWithoutRedirectUrisHasNoRegisteredRedirect(): void
    {
        Passport::resolveClientsUsing(fn () => Passport::client()->forceFill(['name' => 'App']));

        $client = $this->app->make(ClientRepository::class)->find(self::CLIENT_URL);

        $this->assertSame([], $client->redirect_uris);
    }

    public function testUnsavedClientOnlyStoresKnownColumns(): void
    {
        Passport::resolveClientsUsing(fn (string $id, ?Client $stored): ?Client => $stored ?? Passport::client()->forceFill([
            'logo_uri' => 'https://client.example.com/logo.png',
            'redirect_uris' => ['https://client.example.com/callback'],
        ]));

        $this->authorize(self::CLIENT_URL, 'https://client.example.com/callback', UserFactory::new()->create());

        $client = Passport::client()->newQuery()->sole();

        $this->assertSame(self::CLIENT_URL, $client->name);
        $this->assertArrayNotHasKey('logo_uri', $client->getAttributes());
    }

    public function testResolverIsNotCachedAcrossResolvers(): void
    {
        $repository = $this->app->make(ClientRepository::class);

        $this->resolveUnsavedClient(['name' => 'First'], fresh: true);
        $this->assertSame('First', $repository->find(self::CLIENT_URL)->name);

        $this->resolveUnsavedClient(['name' => 'Second'], fresh: true);
        $this->assertSame('Second', $repository->find(self::CLIENT_URL)->name);
    }

    public function testDefaultLookupIsUsedWhenTheResolverReturnsNull(): void
    {
        $client = ClientFactory::new()->asPublic()->create();

        Passport::resolveClientsUsing(fn (string|int $id): ?Client => null);

        $this->actingAs(UserFactory::new()->create(), 'web');

        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => self::CLIENT_URL,
            'redirect_uri' => $client->redirect_uris[0],
            'response_type' => 'code',
            'code_challenge' => Str::random(43),
            'code_challenge_method' => 'S256',
        ]))->assertStatus(401)->assertJsonPath('error', 'invalid_client');

        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $client->getKey(),
            'redirect_uri' => $client->redirect_uris[0],
            'response_type' => 'code',
            'code_challenge' => Str::random(43),
            'code_challenge_method' => 'S256',
        ]))->assertOk()->assertJsonPath('client.id', $client->getKey());
    }

    public function testStatelessIdentifiersAreNotPassedToTheResolver(): void
    {
        $resolved = [];

        Passport::resolveClientsUsing(function (string|int $id) use (&$resolved): ?Client {
            $resolved[] = $id;

            return null;
        });

        $clientId = $this->app->make(ClientRepository::class)
            ->createStatelessAuthorizationCodeGrantClient('Example', ['https://client.example.com/callback']);

        $this->authorize($clientId, 'https://client.example.com/callback', UserFactory::new()->create());

        $client = Passport::client()->newQuery()->sole();

        $this->assertSame($client->getKey(), Passport::authCode()->newQuery()->sole()->client_id);
        $this->assertNotContains($clientId, $resolved);
    }

    /**
     * Resolve the client URL to an unsaved client with the given attributes.
     *
     * @param array<string, mixed> $attributes
     */
    protected function resolveUnsavedClient(array $attributes = [], bool $fresh = false): void
    {
        Passport::resolveClientsUsing(fn (string $id, ?Client $stored): ?Client => match (true) {
            $id !== self::CLIENT_URL => null,
            ! $fresh && ! is_null($stored) => $stored,
            default => Passport::client()->forceFill([
                'name' => self::CLIENT_URL,
                'redirect_uris' => ['https://client.example.com/callback'],
                'grant_types' => ['authorization_code', 'refresh_token'],
                ...$attributes,
            ]),
        });
    }

    /**
     * Authorize the given client identifier and return the code, code verifier and redirect URI.
     *
     * @return array{string, string, string}
     */
    protected function authorize(string $clientId, string $redirect, Authenticatable $user): array
    {
        $verifier = Str::random(128);

        $this->actingAs($user, 'web');

        $authToken = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'read',
            'state' => Str::random(40),
            'code_challenge' => strtr(rtrim(base64_encode(hash('sha256', $verifier, true)), '='), '+/', '-_'),
            'code_challenge_method' => 'S256',
        ]))->assertOk()->json('authToken');

        $location = $this->post('/oauth/authorize/consent', ['auth_token' => $authToken])
            ->assertRedirect()
            ->headers->get('Location');

        parse_str(parse_url($location, PHP_URL_QUERY), $params);

        return [$params['code'], $verifier, $redirect];
    }
}
