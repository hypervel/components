<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Feature;

use Firebase\JWT\JWT;
use Hypervel\Passport\Bridge\ParsedKey;
use Hypervel\Passport\Client;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Database\Factories\ClientFactory;
use Hypervel\Passport\Database\Factories\SigningKeyFactory;
use Hypervel\Passport\Events\AuthorizationRequestValidated;
use Hypervel\Passport\Http\RequestParameters;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PushedAuthorizationRequest;
use Hypervel\Passport\PushedAuthorizationRequestRepository;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Str;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\Concerns\WithHypervelMigrations;
use Hypervel\Testing\TestResponse;
use Hypervel\Tests\Passport\Fixtures\UserFactory;
use League\OAuth2\Server\Exception\OAuthServerException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;

use function array_column;
use function base64_encode;
use function hash;
use function http_build_query;
use function parse_str;
use function parse_url;
use function str_repeat;
use function time;

class PushedAuthorizationRequestTest extends PassportTestCase
{
    use WithHypervelMigrations;

    /**
     * Configure the browser authorization responses.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Passport::tokensCan(['read' => 'Read', 'write' => 'Write']);
        Passport::authorizationView(static fn (array $parameters): array => $parameters);
        Route::get('/login', static fn (): string => 'Login')->name('login');
    }

    public function testPushFreezesParametersAndConsumptionIgnoresBrowserOverrides(): void
    {
        Passport::tokensCanAccess(['https://first.example' => 'First', 'https://second.example' => 'Second']);
        $client = ClientFactory::new()->create(['require_pushed_authorization_requests' => true]);
        $contexts = [];
        Event::listen(AuthorizationRequestValidated::class, static function (AuthorizationRequestValidated $event) use (&$contexts): void {
            $contexts[] = [$event->request->routeIs('passport.par'), $event->parameters];
        });
        $uri = $this->push($client, ['scope' => 'read', 'state' => ' original ', 'resource' => ['https://first.example', 'https://second.example']])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('expires_in', 90)->json('request_uri');
        $stored = Passport::pushedAuthorizationRequest()->newQuery()->sole();
        $this->assertSame(hash('sha256', $uri), $stored->id);
        $this->assertArrayNotHasKey('client_secret', $stored->parameters);
        $this->assertTrue($contexts[0][0]);
        $this->assertArrayNotHasKey('client_secret', $contexts[0][1]);

        $this->actingAs(UserFactory::new()->create(), 'web');
        $url = '/oauth/authorize?' . http_build_query([
            'client_id' => $client->id, 'request_uri' => $uri, 'scope' => 'write',
            'redirect_uri' => 'https://attacker.example/callback', 'state' => 'replaced',
            'resource' => 'https://attacker.example',
        ]);
        $consent = $this->get($url)->assertOk()->assertJsonPath('scopes.0.id', 'read')
            ->assertJsonPath('redirectUri', $client->redirect_uris[0])->json('authToken');
        $this->assertDatabaseCount('oauth_pushed_authorization_requests', 0);
        $this->assertFalse($contexts[1][0]);
        $this->assertSame($contexts[0][1], $contexts[1][1]);
        $location = $this->post('/oauth/authorize/consent', ['auth_token' => $consent])->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $result);
        $this->assertSame(' original ', $result['state']);
        $this->assertSame([
            'https://first.example' => ['read'], 'https://second.example' => ['read'],
        ], Passport::authCode()->sole()->resources);
        $this->get($url)->assertBadRequest()->assertJsonPath('error', 'invalid_request_uri')->assertHeaderMissing('Location');
    }

    public function testPublicClientsCanPushWithPkceAndGuestInteractionsResumeWithoutTheUri(): void
    {
        $client = ClientFactory::new()->create(['secret' => null, 'require_pushed_authorization_requests' => true]);
        $verifier = Str::random(64);
        $uri = $this->push($client, [
            'code_challenge' => JWT::urlsafeB64Encode(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
        ])->assertCreated()->json('request_uri');
        $redirectUri = $client->redirect_uris[0];
        $client->forceFill(['redirect_uris' => ['https://new.example/callback', $redirectUri]])->save();
        $resume = $this->get('/oauth/authorize?' . http_build_query(['client_id' => $client->id, 'request_uri' => $uri]))
            ->assertRedirect()->headers->get('Location');
        $this->assertStringNotContainsString('request_uri', $resume);
        $this->get($resume)->assertRedirectToRoute('login');
        $this->actingAs(UserFactory::new()->create(), 'web');
        $token = $this->get($resume)->assertOk()->assertJsonPath('redirectUri', $redirectUri)->json('authToken');
        $location = $this->post('/oauth/authorize/consent', ['auth_token' => $token])->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($redirectUri . '?', $location);
        $this->assertDatabaseCount('oauth_auth_codes', 1);
        parse_str(parse_url($location, PHP_URL_QUERY), $parameters);
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client->id,
            'code' => $parameters['code'], 'code_verifier' => $verifier,
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function testPushedRegistrationCanBeApprovedWithoutStoringTheClientAtPush(): void
    {
        $identifier = $this->app->make(ClientRepository::class)->createStatelessAuthorizationCodeGrantClient(
            'Reports',
            ['https://reports.example.com/callback']
        );
        $uri = $this->form([
            'client_id' => $identifier, 'response_type' => 'code',
            'code_challenge' => Str::random(43), 'code_challenge_method' => 'S256',
        ])->assertCreated()->json('request_uri');
        $this->assertDatabaseCount('oauth_clients', 0);

        $this->actingAs(UserFactory::new()->create(), 'web');
        $approval = $this->get('/oauth/authorize?' . http_build_query(['client_id' => $identifier, 'request_uri' => $uri]))
            ->assertOk()->json('authToken');
        $this->post('/oauth/authorize/consent', ['auth_token' => $approval])->assertRedirect();
        $this->assertSame(Passport::client()->newQuery()->sole()->getKey(), Passport::authCode()->newQuery()->sole()->client_id);
    }

    public function testBasicAuthenticationDoesNotRequireABodyClientIdentifier(): void
    {
        $client = ClientFactory::new()->create();
        $this->withHeader('Authorization', 'Basic ' . base64_encode($client->id . ':' . $client->plainSecret))
            ->form(['response_type' => 'code'])->assertCreated();
        $this->assertSame($client->id, Passport::pushedAuthorizationRequest()->newQuery()->sole()->parameters['client_id']);
    }

    #[WithConfig('passport.issuer', 'https://auth.example')]
    #[WithConfig('passport.replay.store', 'database')]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testSignedAssertionsAuthenticateOnceAndAreNeverSavedWithTheRequest(bool $useAlias): void
    {
        $material = (new SigningKeyFactory)->definition();
        $client = ClientFactory::new()->create([
            'secret' => null, 'token_endpoint_auth_method' => 'private_key_jwt',
            'token_endpoint_auth_signing_alg' => 'RS256',
            'jwks' => ['keys' => [ParsedKey::fromPublicKey($material['public_key'])->getJwk()]],
        ]);
        $identifier = $useAlias ? 'reports.example.com' : $client->id;
        if ($useAlias) {
            Passport::resolveClientsUsing(fn (string $id) => $id === $identifier ? $client : null);
        }
        $parameters = [
            'response_type' => 'code',
            'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer',
            'client_assertion' => JWT::encode([
                'iss' => $identifier, 'sub' => $identifier, 'aud' => 'https://auth.example',
                'jti' => Str::random(40), 'iat' => time(), 'exp' => time() + 120,
            ], $material['private_key'], 'RS256'),
        ];

        $this->form($parameters)->assertCreated();
        $record = Passport::pushedAuthorizationRequest()->newQuery()->sole();
        $this->assertSame($client->id, $record->client_id);
        $stored = $record->parameters;
        $this->assertSame($identifier, $stored['client_id']);
        $this->assertArrayNotHasKey('client_assertion', $stored);
        $this->assertArrayNotHasKey('client_assertion_type', $stored);
        $this->form($parameters)->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
        $this->assertDatabaseCount('oauth_pushed_authorization_requests', 1);
    }

    public function testPushedRequestRejectsAnIdentifierThatNowResolvesToAnotherClient(): void
    {
        $client = ClientFactory::new()->create();
        $other = ClientFactory::new()->create(['redirect_uris' => $client->redirect_uris]);
        $identifier = 'reports.example.com';
        Passport::resolveClientsUsing(fn (string $id) => $id === $identifier ? $client : null);
        $uri = $this->push($client, ['client_id' => $identifier])->assertCreated()->json('request_uri');

        Passport::resolveClientsUsing(fn (string $id) => $id === $identifier ? $other : null);
        $this->get('/oauth/authorize?' . http_build_query(['client_id' => $identifier, 'request_uri' => $uri]))
            ->assertUnauthorized()->assertHeaderMissing('Location')->assertJsonPath('error', 'invalid_client');
    }

    #[TestWith(['client_secret', 'wrong', 'invalid_client', 401])]
    #[TestWith(['request_uri', 'urn:example:existing', 'invalid_request', 400])]
    #[TestWith(['scope', 'unknown', 'invalid_scope', 400])]
    #[TestWith(['scope', 'write', 'invalid_scope', 400])]
    #[TestWith(['response_mode', 'fragment', 'invalid_request', 400])]
    #[TestWith(['prompt', 'none login', 'invalid_request', 400])]
    #[TestWith(['prompt', 'none 0', 'invalid_request', 400])]
    #[TestWith(['resource', 'https://unknown.example', 'invalid_target', 400])]
    #[TestWith(['state', "\xff", 'invalid_request', 400])]
    public function testInvalidPushesReturnJsonWithoutRedirecting(string $name, string $value, string $error, int $status): void
    {
        $client = ClientFactory::new()->create(['scopes' => ['read']]);
        $response = $this->push($client, [$name => $value]);
        $response->assertStatus($status)->assertJsonPath('error', $error)->assertHeaderMissing('Location');
        $this->assertDatabaseCount('oauth_pushed_authorization_requests', 0);
    }

    public function testExtensionsRejectPushesBeforeStorageWithoutStartingInteractions(): void
    {
        Event::listen(AuthorizationRequestValidated::class, static function (AuthorizationRequestValidated $event): void {
            if ($event->request->routeIs('passport.par')) {
                throw OAuthServerException::invalidRequest('extension');
            }
        });
        $this->push(ClientFactory::new()->create())->assertBadRequest()->assertJsonPath('error', 'invalid_request');
        $this->assertDatabaseCount('oauth_pushed_authorization_requests', 0);
    }

    public function testInspectionPreservesTheReferenceAndRequiresItsClientAndLifetime(): void
    {
        $client = ClientFactory::new()->create();
        $uri = $this->push($client, ['scope' => 'read', 'state' => ' original '])->assertCreated()->json('request_uri');
        $repository = $this->app->make(PushedAuthorizationRequestRepository::class);

        $record = $repository->find($uri, $client->id);
        $this->assertSame(' original ', $record->parameters['state']);
        $this->assertSame(['read'], $record->scopes);
        $this->assertSame($client->redirect_uris[0], $record->redirect_uri);
        $this->assertNull($repository->find($uri, 'not-a-uuid'));
        $this->assertNull($repository->find('unknown-reference', $client->id));
        $this->assertDatabaseCount('oauth_pushed_authorization_requests', 1);

        $this->assertSame($record->id, $repository->consume($uri, $client->id)->id);
        $this->assertNull($repository->find($uri, $client->id));

        $uri = $this->push($client)->assertCreated()->json('request_uri');
        $this->travel(90)->seconds();
        $this->assertNull($repository->find($uri, $client->id));
        $this->assertDatabaseCount('oauth_pushed_authorization_requests', 1);
    }

    public function testWrongClientsCannotConsumeReferencesAndExpiryIsEnforced(): void
    {
        $client = ClientFactory::new()->create();
        $other = ClientFactory::new()->create();
        $uri = $this->push($client)->assertCreated()->json('request_uri');
        $this->get('/oauth/authorize?' . http_build_query(['client_id' => $other->id, 'request_uri' => $uri]))
            ->assertBadRequest()->assertJsonPath('error', 'invalid_request_uri')->assertHeaderMissing('Location');
        $this->assertDatabaseCount('oauth_pushed_authorization_requests', 1);
        $this->travel(91)->seconds();
        $this->get('/oauth/authorize?' . http_build_query(['client_id' => $client->id, 'request_uri' => $uri]))
            ->assertBadRequest()->assertJsonPath('error', 'invalid_request_uri');
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    public function testUnsupportedRequestUrisUseOnlyValidatedCallbacks(bool $invalidCallback, bool $requiresPar): void
    {
        $client = ClientFactory::new()->create(['require_pushed_authorization_requests' => $requiresPar]);
        $response = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => $invalidCallback ? 'https://other.example/callback' : $client->redirect_uris[0],
            'response_type' => 'code',
            'request_uri' => 'https://client.example/request.jwt',
            'state' => ' original state ',
        ]));

        if ($invalidCallback) {
            $response->assertUnauthorized()->assertHeaderMissing('Location')->assertJsonPath('error', 'invalid_client');
        } else {
            $response->assertRedirect();
            $this->assertStringStartsWith($client->redirect_uris[0] . '?', $response->headers->get('Location'));
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $parameters);
            $this->assertSame($requiresPar ? 'invalid_request' : 'request_uri_not_supported', $parameters['error']);
            $this->assertSame(' original state ', $parameters['state']);
        }

        $response->assertSessionMissing('passport.authorizations');
    }

    #[TestWith([[]])]
    #[TestWith([['read']])]
    public function testEffectiveDefaultScopesRemainFrozen(array $ceiling): void
    {
        Passport::defaultScopes(['read']);
        $client = ClientFactory::new()->create(['scopes' => $ceiling]);
        $uri = $this->push($client)->assertCreated()->json('request_uri');
        Passport::defaultScopes(['write']);
        $client->forceFill(['scopes' => ['read', 'write']])->save();
        $this->actingAs(UserFactory::new()->create(), 'web');
        $response = $this->get('/oauth/authorize?' . http_build_query(['client_id' => $client->id, 'request_uri' => $uri]))->assertOk();
        $this->assertSame($ceiling, array_column($response->json('scopes'), 'id'));
    }

    #[TestWith(['scopes', [], 'invalid_scope', true])]
    #[TestWith(['grant_types', [], 'unauthorized_client', true])]
    #[TestWith(['redirect_uris', ['https://other.example/callback'], 'invalid_client', false])]
    public function testConsumptionRechecksChangedClientPolicy(string $name, array $value, string $error, bool $redirect): void
    {
        $client = ClientFactory::new()->create();
        $uri = $this->push($client, ['scope' => 'read'])->assertCreated()->json('request_uri');
        $client->forceFill([$name => $value])->save();
        $response = $this->get('/oauth/authorize?' . http_build_query(['client_id' => $client->id, 'request_uri' => $uri]));

        if ($redirect) {
            $response->assertRedirect();
            parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $parameters);
            $this->assertSame($error, $parameters['error']);
        } else {
            $response->assertUnauthorized()->assertJsonPath('error', $error)->assertHeaderMissing('Location');
        }

        $this->assertDatabaseCount('oauth_pushed_authorization_requests', 0);
        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }

    public function testRequiredParRejectsDirectRequestsAndPreviouslySavedDirectInteractions(): void
    {
        $client = ClientFactory::new()->create();
        $this->actingAs(UserFactory::new()->create(), 'web');
        $url = '/oauth/authorize?' . http_build_query(['client_id' => $client->id, 'response_type' => 'code']);
        $token = $this->get($url)->assertOk()->json('authToken');
        $client->forceFill(['require_pushed_authorization_requests' => true])->save();

        foreach ([$url, route('passport.authorizations.resume', ['authorization' => $token])] as $request) {
            $location = $this->get($request)->assertRedirect()->headers->get('Location');
            parse_str(parse_url($location, PHP_URL_QUERY), $parameters);
            $this->assertSame('invalid_request', $parameters['error']);
        }

        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }

    public function testConsumptionRejectsAnApplicationTransactionWithoutDeletingTheReference(): void
    {
        $client = ClientFactory::new()->create();
        $uri = $this->push($client)->assertCreated()->json('request_uri');
        DB::beginTransaction();

        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('cannot run inside an application transaction');
            $this->app->make(PushedAuthorizationRequestRepository::class)->consume($uri, $client->id);
        } finally {
            $this->assertDatabaseCount('oauth_pushed_authorization_requests', 1);
            DB::rollBack();
        }
    }

    public function testPushRequiresBoundedFormInput(): void
    {
        $this->postJson('/oauth/par', ['response_type' => 'code'])->assertBadRequest()->assertJsonPath('error', 'invalid_request');
        $this->form(['state' => str_repeat('a', RequestParameters::MAX_ENCODED_LENGTH)])
            ->assertStatus(413)->assertJsonPath('error', 'invalid_request')->assertHeaderMissing('Location');
    }

    public function testReplacementModelStoresPushedRequests(): void
    {
        Passport::usePushedAuthorizationRequestModel(CustomPushedAuthorizationRequest::class);
        $this->push(ClientFactory::new()->create())->assertCreated();
        $this->assertSame(CustomPushedAuthorizationRequest::class, Passport::pushedAuthorizationRequestModel());
        $this->assertInstanceOf(CustomPushedAuthorizationRequest::class, Passport::pushedAuthorizationRequest()->newQuery()->sole());
    }

    /**
     * Push a client's request with its configured credentials.
     */
    protected function push(Client $client, array $parameters = []): TestResponse
    {
        return $this->form([
            'client_id' => $client->id, 'response_type' => 'code',
            ...($client->plainSecret === null ? [] : ['client_secret' => $client->plainSecret]),
            ...$parameters,
        ]);
    }

    /**
     * Send the protocol's raw form encoding.
     */
    protected function form(array $parameters): TestResponse
    {
        return $this->call('POST', '/oauth/par', [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]), RequestParameters::toQuery($parameters));
    }
}

class CustomPushedAuthorizationRequest extends PushedAuthorizationRequest
{
}
