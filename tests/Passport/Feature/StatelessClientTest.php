<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Feature;

use DateInterval;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Database\Events\QueryExecuted;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Http\Request;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Passport;
use Hypervel\Support\Facades\Crypt;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Once;
use Hypervel\Support\Str;
use Hypervel\Testbench\Concerns\WithHypervelMigrations;
use Hypervel\Tests\Passport\Fixtures\UserFactory;
use PHPUnit\Framework\Attributes\TestWith;

use function base64_decode;
use function base64_encode;
use function hash;
use function http_build_query;
use function in_array;
use function json_decode;
use function json_encode;
use function parse_str;
use function parse_url;
use function rtrim;
use function str_contains;
use function strlen;
use function strtr;
use function substr;
use function time;

class StatelessClientTest extends PassportTestCase
{
    use WithHypervelMigrations;

    private const string REDIRECT = 'https://client.example.com/callback';

    protected function setUp(): void
    {
        parent::setUp();

        Passport::tokensCan(['read' => 'Read']);
        Passport::authorizationView(fn ($params) => $params);
    }

    public function testStatelessClientCompletesTheAuthorizationCodeFlow(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->assertStringStartsWith(ClientRepository::STATELESS_PREFIX, $clientId);
        $this->assertSame(0, Passport::client()->newQuery()->count());

        $user = UserFactory::new()->create();
        [$code, $verifier] = $this->authorize($clientId, $user);

        $client = Passport::client()->newQuery()->sole();
        $this->assertSame('Example', $client->name);
        $this->assertSame([self::REDIRECT], $client->redirect_uris);
        $this->assertSame(['authorization_code', 'refresh_token'], $client->grant_types);
        $this->assertNull($client->secret);
        $this->assertSame($client->getKey(), Passport::authCode()->newQuery()->sole()->client_id);

        Once::flush();
        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertOk()->json();

        Route::get('/foo', fn (Request $request) => $request->user()->currentAccessToken()->toArray())->middleware('auth:passport');

        Once::flush();
        $this->withToken($tokens['access_token'])->getJson('/foo')
            ->assertOk()
            ->assertJsonPath('oauth_client_id', $client->getKey())
            ->assertJsonPath('oauth_user_id', (string) $user->getKey());

        Once::flush();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function testNothingIsStoredUntilTheUserApproves(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        Route::get('/login', fn () => 'login')->name('login');

        $response = $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId))->assertRedirect();
        $this->get($response->headers->get('Location'))->assertRedirect('/login');
        $this->assertSame(0, Passport::client()->newQuery()->count());

        $this->actingAs(UserFactory::new()->create(), 'web');

        Once::flush();
        $authToken = $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId))
            ->assertOk()
            ->assertJsonPath('client.name', 'Example')
            ->json('authToken');
        $this->assertSame(0, Passport::client()->newQuery()->count());

        $this->delete('/oauth/authorize/consent', ['auth_token' => $authToken])->assertRedirect();
        $this->assertSame(0, Passport::client()->newQuery()->count());
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
    }

    public function testTheSameIdentifierReusesTheStoredClient(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->authorize($clientId, UserFactory::new()->create());
        Once::flush();
        $this->authorize($clientId, UserFactory::new()->create());

        $this->assertSame(1, Passport::client()->newQuery()->count());
        $this->assertSame(1, Passport::authCode()->newQuery()->distinct()->count('client_id'));
    }

    public function testEquivalentEncodingsOfAnIdentifierUseTheSameClient(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->authorize($clientId, UserFactory::new()->create());

        $stored = Passport::client()->newQuery()->sole();
        $prefix = ClientRepository::STATELESS_PREFIX;
        $payload = substr($clientId, strlen($prefix));
        $outer = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);

        $variants = [
            $clientId . '==',
            $prefix . substr($payload, 0, 10) . '.' . substr($payload, 10),
            ClientRepository::STATELESS_PREFIX . rtrim(strtr(base64_encode(json_encode($outer, JSON_PRETTY_PRINT)), '+/', '-_'), '='),
        ];

        foreach ($variants as $variant) {
            $this->assertSame($stored->getKey(), $this->clients()->findActive($variant)?->getKey());
        }

        $stored->revoke();
        foreach ($variants as $variant) {
            $this->assertNull($this->clients()->findActive($variant));
        }

        $this->assertSame(1, Passport::client()->newQuery()->count());
    }

    public function testEachRegistrationGetsItsOwnClient(): void
    {
        $first = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $second = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->assertNotSame($first, $second);

        $this->authorize($first, UserFactory::new()->create());
        Once::flush();
        $this->authorize($second, UserFactory::new()->create());

        $this->assertSame(2, Passport::client()->newQuery()->count());
    }

    public function testRevokedClientCannotBeUsed(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        [$code, $verifier] = $this->authorize($clientId, UserFactory::new()->create());

        Passport::client()->newQuery()->sole()->forceFill(['revoked' => true])->save();

        Once::flush();
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_client');

        Once::flush();
        $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId))
            ->assertStatus(401)
            ->assertJsonPath('error', 'invalid_client');

        $this->assertSame(1, Passport::client()->newQuery()->count());
    }

    public function testDeletingAClientEndsItsPendingAndRememberedApprovals(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $user = UserFactory::new()->create();

        $this->authorize($clientId, $user);

        $client = Passport::client()->newQuery()->sole();
        $pending = $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId) . '&prompt=consent')
            ->assertOk()->json('authToken');
        $client->delete();

        $this->authorize($clientId, $user);
        $replacement = Passport::client()->newQuery()->sole();
        $this->assertNotSame($client->getKey(), $replacement->getKey());
        $this->assertSame($client->registration_id, $replacement->registration_id);
        $this->post('/oauth/authorize/consent', ['auth_token' => $pending])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
    }

    public function testDeletedClientWithActiveTokensIsNotRestored(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $user = UserFactory::new()->create();

        [$code, $verifier] = $this->authorize($clientId, $user);

        Once::flush();
        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertOk()->json();

        Passport::client()->newQuery()->sole()->delete();
        Passport::authCode()->newQuery()->delete();
        $this->authorize($clientId, $user);

        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
    }

    public function testRefreshTokensOfADeletedClientAreNotAcceptedWhenTheClientIsRestored(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        [$code, $verifier] = $this->authorize($clientId, UserFactory::new()->create());

        Once::flush();
        $refreshToken = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => $code,
            'code_verifier' => $verifier,
        ])->assertOk()->json('refresh_token');

        $client = Passport::client()->newQuery()->sole();
        $client->tokens()->delete();
        Passport::authCode()->newQuery()->where('client_id', $client->getKey())->delete();
        $client->delete();

        Once::flush();
        $this->authorize($clientId, UserFactory::new()->create());

        Once::flush();
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function testInvalidIdentifiersAreRejected(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $encoded = fn (array $payload) => ClientRepository::STATELESS_PREFIX . rtrim(strtr(Crypt::encryptString(json_encode($payload)), '+/', '-_'), '=');

        $identifiers = [
            ClientRepository::STATELESS_PREFIX,
            ClientRepository::STATELESS_PREFIX . 'foo',
            substr($clientId, 0, -4) . 'AAAA',
            $encoded(['typ' => 'other', 'name' => 'Example', 'redirect_uris' => [self::REDIRECT], 'attributes' => [], 'iat' => time()]),
            $encoded(['typ' => 'passport_client', 'name' => 'Example', 'redirect_uris' => self::REDIRECT, 'attributes' => [], 'iat' => time()]),
            ClientRepository::STATELESS_PREFIX . rtrim(strtr(Crypt::encryptString('not json'), '+/', '-_'), '='),
        ];

        $this->actingAs(UserFactory::new()->create(), 'web');

        foreach ($identifiers as $identifier) {
            $this->assertNull($this->clients()->find($identifier));

            $this->get('/oauth/authorize?' . $this->authorizeQuery($identifier))
                ->assertStatus(401)
                ->assertJsonPath('error', 'invalid_client');
        }

        $this->assertSame(0, Passport::client()->newQuery()->count());
    }

    public function testUnapprovedIdentifiersExpire(): void
    {
        Passport::statelessClientsExpireIn(new DateInterval('P1D'));

        $unapproved = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $approved = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->authorize($approved, UserFactory::new()->create());

        $this->travel(2)->days();
        Once::flush();

        $this->assertNull($this->clients()->find($unapproved));
        $this->assertNotNull($this->clients()->find($approved));

        $this->authorize($approved, UserFactory::new()->create());
        $this->assertSame(1, Passport::client()->newQuery()->count());
    }

    public function testUnsavedClientCannotUseOtherGrants(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->post('/oauth/device/code', ['client_id' => $clientId])
            ->assertStatus(400)
            ->assertJsonPath('error', 'unauthorized_client');

        // REMOVED: The implicit grant is not supported.
        $this->assertSame(0, Passport::client()->newQuery()->count());
    }

    public function testConcurrentFirstApprovalsUseOneClient(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->actingAs(UserFactory::new()->create(), 'web');

        $authToken = $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId))->assertOk()->json('authToken');

        $winner = (string) Str::uuid7();
        $inserted = false;
        Passport::authenticateClientsUsing(static function (Client $client) use ($winner, &$inserted): bool {
            if (! $inserted && ! $client->exists) {
                // Model another approval committing after this request's registration lookup.
                DB::table($client->getTable())->insert([...$client->getAttributes(), 'id' => $winner]);
                $inserted = true;
            }

            return true;
        });

        $this->post('/oauth/authorize/consent', ['auth_token' => $authToken])->assertRedirect();

        $this->assertSame($winner, Passport::client()->newQuery()->sole()->getKey());
        $this->assertSame($winner, Passport::authCode()->newQuery()->sole()->client_id);
    }

    #[TestWith([['redirect_uris' => ['https://client.example.com/new-callback']]])]
    #[TestWith([['revoked' => true]])]
    public function testClientMadeIneligibleDuringCreationReturnsALocalError(array $changes): void
    {
        $identifier = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $this->actingAs(UserFactory::new()->create(), 'web');
        $authToken = $this->get('/oauth/authorize?' . $this->authorizeQuery($identifier))->assertOk()->json('authToken');
        Client::creating(static fn (Client $client) => $client->forceFill($changes));

        $this->post('/oauth/authorize/consent', ['auth_token' => $authToken])
            ->assertUnauthorized()->assertHeaderMissing('Location')->assertJsonPath('error', 'access_denied');
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
        $this->assertSame(0, Passport::consent()->newQuery()->count());
    }

    public function testFirstApprovalHonorsTheStoredClientsProvider(): void
    {
        $identifier = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $this->actingAs(UserFactory::new()->create(), 'web');
        $authToken = $this->get('/oauth/authorize?' . $this->authorizeQuery($identifier))->assertOk()->json('authToken');
        Client::creating(static fn (Client $client) => $client->forceFill(['provider' => 'admins']));

        $this->post('/oauth/authorize/consent', ['auth_token' => $authToken])->assertRedirectContains('error=unauthorized_client');
        $this->assertDatabaseCount('oauth_clients', 0);
        $this->assertDatabaseCount('oauth_consents', 0);
        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }

    public function testAttributesAreOnlyStoredForExistingColumns(): void
    {
        Schema::table('oauth_clients', function (Blueprint $table) {
            $table->string('logo_uri')->nullable();
        });

        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT], [
            'id' => 'not-the-key',
            'logo_uri' => 'https://client.example.com/logo.png',
            'unknown' => 'value',
            'secret' => 'secret',
            'revoked' => true,
            'grant_types' => ['client_credentials'],
        ]);

        $columnReads = 0;
        DB::listen(static function (QueryExecuted $query) use (&$columnReads): void {
            if (str_contains($query->sql, 'pragma_table_xinfo')) {
                ++$columnReads;
            }
        });
        $this->clients()->find($clientId);
        $this->clients()->find($clientId);
        $this->assertSame(1, $columnReads);

        $this->authorize($clientId, UserFactory::new()->create());

        $client = Passport::client()->newQuery()->sole();
        $this->assertTrue(Str::isUuid($client->getKey()));
        $this->assertSame('https://client.example.com/logo.png', $client->logo_uri);
        $this->assertNull($client->secret);
        $this->assertFalse($client->revoked);
        $this->assertSame(['authorization_code', 'refresh_token'], $client->grant_types);
    }

    // REMOVED: Integer client IDs and schemas without grant_types are not supported.

    public function testRepositoryOverridesReceiveTheClientTableColumns(): void
    {
        $repository = new class extends ClientRepository {
            protected function redirectAndGrantAttributes(array $columns, array $grantTypes, array $redirectUris): array
            {
                return [
                    ...parent::redirectAndGrantAttributes($columns, $grantTypes, $redirectUris),
                    'require_pushed_authorization_requests' => in_array('require_pushed_authorization_requests', $columns, true),
                ];
            }
        };
        $client = $repository->createAuthorizationCodeGrantClient('Regular', [self::REDIRECT]);
        $this->assertTrue($client->require_pushed_authorization_requests);
        $id = $repository->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);
        $this->assertTrue($repository->find($id)->require_pushed_authorization_requests);
    }

    public function testStatelessClientsAreNeverFirstParty(): void
    {
        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $unsaved = $this->clients()->find($clientId);
        $this->assertTrue($unsaved->stateless());
        $this->assertFalse($unsaved->firstParty());

        $this->authorize($clientId, UserFactory::new()->create());
        Once::flush();

        $stored = Passport::client()->newQuery()->sole();
        $this->assertTrue($stored->stateless());
        $this->assertFalse($stored->firstParty());

        $regular = $this->clients()->createAuthorizationCodeGrantClient('Regular', [self::REDIRECT]);
        $this->assertFalse($regular->stateless());
        $this->assertTrue($regular->firstParty());
    }

    public function testFirstPartySkipsAuthorizationStillPromptsStatelessClients(): void
    {
        Passport::useClientModel(StatelessClientTestFirstPartyClient::class);
        $this->beforeApplicationDestroyed(fn () => Passport::useClientModel(Client::class));

        $clientId = $this->clients()->createStatelessAuthorizationCodeGrantClient('Example', [self::REDIRECT]);

        $this->actingAs(UserFactory::new()->create(), 'web');

        $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId))
            ->assertOk()
            ->assertJsonPath('client.name', 'Example');

        $this->assertSame(0, Passport::authCode()->newQuery()->count());
    }

    protected function clients(): ClientRepository
    {
        return $this->app->make(ClientRepository::class);
    }

    protected function authorizeQuery(string $clientId, string $challenge = ''): string
    {
        return http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'scope' => 'read',
            'state' => Str::random(40),
            'code_challenge' => $challenge ?: Str::random(43),
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Authorize the given client identifier and return the code and code verifier.
     *
     * @return array{string, string}
     */
    protected function authorize(string $clientId, Authenticatable $user): array
    {
        $verifier = Str::random(128);
        $challenge = strtr(rtrim(base64_encode(hash('sha256', $verifier, true)), '='), '+/', '-_');

        $this->actingAs($user, 'web');

        $authToken = $this->get('/oauth/authorize?' . $this->authorizeQuery($clientId, $challenge))->assertOk()->json('authToken');

        $location = $this->post('/oauth/authorize/consent', ['auth_token' => $authToken])
            ->assertRedirect()
            ->headers->get('Location');

        parse_str(parse_url($location, PHP_URL_QUERY), $params);

        return [$params['code'], $verifier];
    }
}

class StatelessClientTestFirstPartyClient extends Client
{
    protected ?string $table = 'oauth_clients';

    public function skipsAuthorization(Authenticatable $user, array $scopes): bool
    {
        return $this->firstParty();
    }
}
