<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Http\Request;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Events\AccessTokenCreated;
use Hypervel\Passport\Http\Controllers\AccessTokenController;
use Hypervel\Passport\Http\RequestParameters;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantAuthCode;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantConsent;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantDeviceCode;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshToken;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantToken;
use Hypervel\Passport\Passport;
use Hypervel\RateLimiter\Limit;
use Hypervel\Routing\Router;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\RateLimiter;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Contracts\UnresolvedTenantHandler;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Http\Middleware\VerifyTenantAccess;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Resolution\DomainRole;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantAccessGrantManager;
use Hypervel\Tenancy\Urls\TenantUrlGenerator;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Passport\Tenancy\Fixtures\TenantUser;
use Hypervel\Tests\Passport\Tenancy\Fixtures\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

use function http_build_query;
use function implode;
use function is_bool;
use function is_string;
use function parse_str;
use function parse_url;
use function str_split;
use function strtolower;
use function substr_count;

class PassportOAuthFlowTest extends PassportTestCase
{
    // Methods and data sets switch between tenant-owned and shared client schemas.
    protected bool $migrateRefresh = true;

    /**
     * Render consent data directly so tests can complete the real flow.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        Passport::ignoreRoutes();
        $data = $this->providedData();
        if ($this->dataName() === 'shared client') {
            $app->make('config')->set('passport.tenancy.clients', 'shared');
        } elseif (is_bool($data[0] ?? null) && is_string($data[1] ?? null)) {
            if ($data[0]) {
                Passport::enableDynamicClientRegistration();
            }

            $app->make('config')->set('passport.tenancy.clients', $data[1]);
        }
        $app->make('config')->set([
            'tenancy.urls.origin_role' => null,
            'passport.guard' => null,
            'tenancy.roles.oauth' => [
                'guard' => 'web', 'requires_tenant' => true, 'session' => null,
                'resolver' => 'path', 'port' => null, 'on_unresolved' => PassportOrganizationChoice::class, 'canonical_default' => 'serve',
            ],
        ]);
        Passport::authorizationView(fn (array $parameters): array => $parameters);
        Passport::deviceAuthorizationView(fn (array $parameters): array => $parameters);
        Passport::deviceUserCodeView(fn (array $parameters): array => $parameters);
    }

    /**
     * Register Passport's shared-server routes alongside the test login and chooser routes.
     */
    protected function defineRoutes(Router $router): void
    {
        Passport::sharedServerRoutes(role: 'oauth');

        Route::get('/{tenant}/login', [PassportOAuthTestRoutesController::class, 'loginForm'])
            ->middleware(['tenancy.resolve:oauth', 'tenancy.require', 'web'])->name('login');
        Route::post('/{tenant}/login', [PassportOAuthTestRoutesController::class, 'login'])
            ->middleware(['tenancy.resolve:oauth', 'tenancy.require', 'web']);
        Route::post('/choose-organization', [PassportOAuthTestRoutesController::class, 'chooseOrganization'])
            ->middleware('web');

        // Also exercise an exchange on the wrong tenant's resolved endpoint.
        Route::post('/{tenant}/oauth/token', [AccessTokenController::class, 'issueToken'])
            ->middleware(['tenancy.resolve:oauth', 'tenancy.require', 'throttle:passport']);
    }

    /**
     * Use global client registrations for the consent-isolation scenario.
     */
    protected function useSharedClients(Application $app): void
    {
        $app->make('config')->set('passport.tenancy.clients', 'shared');
    }

    /**
     * Configure an unsupported browser resolver for the shared entry controllers.
     */
    protected function useDomainBrowserRole(Application $app): void
    {
        $app->booting(static fn () => $app->make('config')->set('tenancy.roles.oauth.resolver', 'domain'));
    }

    #[DefineEnvironment('useDomainBrowserRole')]
    #[TestWith(['/oauth/authorize', 'authorization'])]
    #[TestWith(['/oauth/device', 'device'])]
    public function testSharedEntriesRequireAPathResolvedBrowserRole(string $url, string $entry): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage("The shared {$entry} entry requires a path-resolved browser role [oauth]. Keep tenant browser interactions on the shared login host.");

        $this->get($url);
    }

    public function testSharedMetadataPublishesStableEndpointsWithoutATenantParameter(): void
    {
        config(['passport.issuer' => 'https://localhost']);
        $this->get('https://localhost/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('authorization_endpoint', 'https://localhost/oauth/authorize')
            ->assertJsonPath('token_endpoint', 'https://localhost/oauth/token')
            ->assertJsonPath('device_authorization_endpoint', 'https://localhost/oauth/device/code')
            ->assertJsonPath('pushed_authorization_request_endpoint', 'https://localhost/oauth/par')
            ->assertJsonPath('introspection_endpoint', 'https://localhost/oauth/introspect')
            ->assertJsonMissingPath('registration_endpoint')->assertHeader('ETag');
        $this->get('https://localhost/oauth/jwks')->assertOk()->assertJsonStructure(['keys' => [['kty', 'n', 'e']]])
            ->assertHeader('ETag');
    }

    #[DataProvider('membershipOwners')]
    public function testSharedEndpointRechecksMembershipAtCodeExchangeAndRefresh(bool $sharedClient): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'App',
            ['https://app.example/callback'],
        );
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $user->grantTenantAccess($tenant);
        if ($sharedClient) {
            /** @var SharedClient $client */
            $client->grantTenantAccess($tenant);
        }
        /** @var SharedClient|User $subject */
        $subject = $sharedClient ? $client : $user;
        $this->actingAs($user, 'web');
        $tenancy->forgetTenant();

        $consent = $this->get('/owner/oauth/authorize?' . http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'response_type' => 'code',
        ]))->assertOk()->json();
        $redirect = $this->post('/owner/oauth/authorize/consent', ['auth_token' => $consent['authToken']])->assertRedirect();
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $code = TenantAuthCode::sole();
        $this->assertSame($tenant->id, $code->tenant_id);
        $this->assertSame('users', $code->provider);
        $tenancy->setTenant(null);
        $subject->revokeTenantAccess($tenant);
        $events = 0;
        Event::listen(AccessTokenCreated::class, function () use (&$events): void {
            ++$events;
        });
        $exchange = [
            'grant_type' => 'authorization_code',
            'client_id' => $client->id,
            'client_secret' => $client->plainSecret,
            'redirect_uri' => $client->redirect_uris[0],
            'code' => $parameters['code'],
        ];

        $this->post('/oauth/token', $exchange)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertFalse($code->fresh()->revoked);
        $this->assertSame(0, TenantToken::count());
        $this->assertSame(0, $events);
        $this->assertNull($tenancy->tenantKey());
        $subject->grantTenantAccess($tenant);
        $tokens = $this->post('/oauth/token', $exchange)->assertOk()->json();
        $codeExchange = $exchange;
        $this->assertTrue($code->fresh()->revoked);
        $this->assertSame($tenant->id, TenantToken::sole()->tenant_id);
        $refresh = TenantRefreshToken::sole();
        $this->assertSame($tenant->id, $refresh->tenant_id);
        $this->assertSame(1, $events);
        $subject->revokeTenantAccess($tenant);
        $exchange = [
            'grant_type' => 'refresh_token',
            'client_id' => $client->id,
            'client_secret' => $client->plainSecret,
            'refresh_token' => $tokens['refresh_token'],
        ];

        if ($sharedClient) {
            $this->post('/oauth/introspect', [
                'client_id' => $client->id, 'client_secret' => $client->plainSecret, 'token' => $tokens['refresh_token'],
            ])->assertOk()->assertExactJson(['active' => false]);
        }

        $this->post('/oauth/token', $exchange)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertFalse($refresh->fresh()->revoked);
        $this->assertSame(1, TenantToken::count());
        $this->assertSame(1, $events);
        $subject->grantTenantAccess($tenant);
        $this->post('/oauth/introspect', [
            'client_id' => $client->id, 'client_secret' => $client->plainSecret, 'token' => $tokens['refresh_token'],
        ])->assertOk()->assertJsonPath('active', true);
        $this->post('/oauth/token', $exchange)->assertOk();
        $this->assertTrue($refresh->fresh()->revoked);
        $this->assertSame(2, $events);
        $this->assertNull($tenancy->tenantKey());

        $this->post('/oauth/token', $codeExchange)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertFalse(TenantToken::where('revoked', false)->exists());
        $this->assertFalse(TenantRefreshToken::where('revoked', false)->exists());
        $this->assertNull($tenancy->tenantKey());
    }

    /**
     * Exercise user membership and shared-client authorization independently.
     */
    public static function membershipOwners(): array
    {
        return ['global user' => [false], 'shared client' => [true]];
    }

    public function testSuspensionMakesRefreshIntrospectionInactiveButStillAllowsRevocation(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('App', ['https://app.example/callback']);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $this->app->make(TenantAccessGrantManager::class)->grant($user, $tenant);
        $this->actingAs($user, 'web');
        $tenancy->forgetTenant();
        $presentation = $this->get('/owner/oauth/authorize?' . http_build_query(['client_id' => $client->id, 'response_type' => 'code']))
            ->assertOk()->json();
        $response = $this->post('/owner/oauth/authorize/consent', ['auth_token' => $presentation['authToken']])->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'code' => $parameters['code'],
        ])->assertOk()->json();
        $form = ['client_id' => $client->id, 'client_secret' => $client->plainSecret, 'token' => $tokens['refresh_token']];
        $this->post('/oauth/introspect', $form)->assertOk()->assertJsonPath('active', true);
        $this->app->make(SuspendTenant::class)->handle($tenant);
        $this->post('/oauth/introspect', $form)->assertOk()->assertExactJson(['active' => false]);
        $this->post('/oauth/revoke', $form)->assertOk();
        $this->assertTrue(TenantRefreshToken::sole()->revoked);
        $this->assertTrue(TenantToken::sole()->revoked);
    }

    #[DefineEnvironment('useSharedClients')]
    public function testResourceServerIntrospectionRequiresAccessToTheCredentialsTenant(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $clients = $this->app->make(ClientRepository::class);
        /** @var SharedClient $issuer */
        $issuer = $clients->createClientCredentialsGrantClient('Application');
        /** @var SharedClient $inspector */
        $inspector = $clients->createClientCredentialsGrantClient('Resource server');
        $issuer->grantTenantAccess($second);
        $inspector->grantTenantAccess($first);
        $token = $this->post('/second/oauth/token', [
            'grant_type' => 'client_credentials', 'client_id' => $issuer->id, 'client_secret' => $issuer->plainSecret,
        ])->assertOk()->json('access_token');
        Passport::authorizeIntrospectionUsing(static fn ($client): bool => $client->id === $inspector->id);
        $form = ['client_id' => $inspector->id, 'client_secret' => $inspector->plainSecret, 'token' => $token];
        $this->post('/oauth/introspect', $form)->assertOk()->assertExactJson(['active' => false]);
        $inspector->grantTenantAccess($second);
        $this->post('/oauth/introspect', $form)->assertOk()->assertJsonPath('active', true);
    }

    public function testSharedAuthorizationPostPreservesResourcesAndStateThroughGuestLoginAndConsent(): void
    {
        Passport::tokensCanAccess(['https://api.example/first' => 'First API', 'https://api.example/second' => 'Second API']);
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('App', ['https://app.example/callback']);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $this->app->make(TenantAccessGrantManager::class)->grant($user, $tenant);
        $tenancy->forgetTenant();
        $parameters = http_build_query(['client_id' => $client->id, 'response_type' => 'code', 'state' => ' exact + state '])
            . '&resource=https%3A%2F%2Fapi.example%2Ffirst&resource=https%3A%2F%2Fapi.example%2Fsecond';
        $entry = $this->call('POST', '/oauth/authorize', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: $parameters)
            ->assertStatus(303)->headers->get('Location');
        $this->assertStringContainsString('/owner/oauth/authorize?', $entry);
        $this->assertSame(2, substr_count($entry, 'resource='));
        $resume = $this->get($entry)->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/owner/oauth/authorize/resume/', $resume);
        $this->get($resume)->assertRedirectToRoute('login', ['tenant' => 'owner']);
        $this->post('/owner/login', ['user_id' => $user->id])->assertRedirect($resume);
        $consent = $this->get($resume)->assertOk()->json();
        $response = $this->post('/owner/oauth/authorize/consent', ['auth_token' => $consent['authToken']])->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $result);
        $this->assertSame(' exact + state ', $result['state']);
        $this->assertSame(['https://api.example/first' => [], 'https://api.example/second' => []], TenantAuthCode::sole()->resources);
        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'code' => $result['code'],
            'resource' => 'https://api.example/first',
        ])->assertOk();
        $this->assertSame($tenant->id, TenantToken::sole()->tenant_id);
    }

    #[DefineEnvironment('useSharedClients')]
    public function testSharedClientPostReachesTheApplicationChooserThroughAGet(): void
    {
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('Shared', ['https://app.example/callback']);
        $parameters = ['client_id' => $client->id, 'response_type' => 'code', 'state' => ' original state '];
        $location = $this->call('POST', '/oauth/authorize', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query($parameters))
            ->assertStatus(303)->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private')->headers->get('Location');
        $this->assertStringContainsString('/oauth/authorize?', $location);
        $this->get($location)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['parameters' => $parameters, 'role' => 'oauth']);
        $this->assertSame(0, TenantAuthCode::count());
        $tenant = $this->tenant('owner');
        $client->grantTenantAccess($tenant);
        $selected = $this->call('POST', '/choose-organization', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query([
            ...$parameters, 'organization' => 'owner',
        ]))->assertStatus(303)->headers->get('Location');
        $this->assertStringContainsString('/owner/oauth/authorize?', $selected);
        $resume = $this->get($selected)->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('/owner/oauth/authorize/resume/', $resume);
    }

    #[DefineEnvironment('useSharedClients')]
    public function testSharedPushedAuthorizationUsesSavedInteractionParametersWithoutConsumingTheReference(): void
    {
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('App', ['https://app.example/callback']);
        $identifier = 'reports.example.com';
        Passport::resolveClientsUsing(static fn (string $id) => $id === $identifier ? $client : null);
        $pushed = $this->call('POST', '/oauth/par', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query([
            'client_id' => $identifier, 'client_secret' => $client->plainSecret, 'response_type' => 'code',
            'prompt' => 'none', 'state' => ' saved state ', 'response_mode' => 'form_post',
        ]))->assertCreated()->json('request_uri');
        $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $identifier, 'request_uri' => $pushed, 'prompt' => 'consent',
            'state' => 'replacement', 'response_mode' => 'query', 'redirect_uri' => 'https://attacker.example',
        ]))->assertOk()->assertSee('action="https://app.example/callback"', false)
            ->assertSee('name="error" value="interaction_required"', false)
            ->assertSee('name="state" value=" saved state "', false)->assertDontSee('replacement');
        $this->assertSame(1, Passport::pushedAuthorizationRequest()->count());
        $this->get('/oauth/authorize?' . http_build_query(['client_id' => $identifier, 'request_uri' => $pushed . 'bad']))
            ->assertBadRequest()->assertJsonPath('error', 'invalid_request_uri');
        $this->get('/oauth/authorize?' . http_build_query(['request_uri' => $pushed]))
            ->assertBadRequest()->assertJsonPath('error', 'invalid_request');

        $tenant = $this->tenant('owner');
        $client->grantTenantAccess($tenant);
        $entry = $this->post('/choose-organization', ['organization' => 'owner', 'client_id' => $identifier, 'request_uri' => $pushed])
            ->assertStatus(303)->headers->get('Location');
        $this->assertSame(1, Passport::pushedAuthorizationRequest()->count());
        $this->get($entry)->assertOk()->assertSee('name="error" value="login_required"', false);
        $this->assertSame(0, Passport::pushedAuthorizationRequest()->count());
        $this->get($entry)->assertBadRequest()->assertJsonPath('error', 'invalid_request_uri');
    }

    #[DefineEnvironment('useSharedClients')]
    public function testSharedAuthorizationReturnsUnsupportedRequestUriThroughTheValidatedCallback(): void
    {
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient('App', ['https://app.example/callback']);
        $response = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $client->id, 'response_type' => 'code',
            'request_uri' => 'https://app.example/request.jwt', 'state' => ' original state ',
        ]))->assertRedirect();
        $this->assertStringStartsWith('https://app.example/callback?', $response->headers->get('Location'));
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $this->assertSame('request_uri_not_supported', $parameters['error']);
        $this->assertSame(' original state ', $parameters['state']);
        $response->assertSessionMissing('passport.authorizations');
    }

    #[DefineEnvironment('useSharedClients')]
    public function testSharedClientConsentHistoryAndPendingApprovalStayWithTheirTenant(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $tenancy = $this->app->make(TenancyManager::class);
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Shared',
            ['https://app.example/callback'],
        );
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);

        foreach ([$first, $second] as $tenant) {
            $client->grantTenantAccess($tenant);
            $user->grantTenantAccess($tenant);
        }

        $tenancy->setTenant($first);
        TenantConsent::create([
            'client_id' => $client->id,
            'user_id' => $user->id,
            'provider' => 'users',
            'scopes' => [],
            'permissions' => [],
            'remembered_until' => now()->addHour(),
        ]);
        $this->actingAs($user, 'web');
        $authorization = '/oauth/authorize?' . http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'response_type' => 'code',
        ]);
        $tenancy->forgetTenant();
        $redirect = $this->get('/first' . $authorization)->assertRedirect();
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $code = TenantAuthCode::sole();
        $this->post('/second/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'redirect_uri' => $client->redirect_uris[0],
            'code' => $parameters['code'],
        ])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertFalse($code->fresh()->revoked);
        $this->assertSame(1, TenantAuthCode::count());
        $consent = $this->get('/second' . $authorization)->assertOk()->json();
        $denied = $this->post('/first/oauth/authorize/consent', ['auth_token' => $consent['authToken']])
            ->assertRedirect();
        $this->assertStringStartsWith($client->redirect_uris[0] . '?', $denied->headers->get('Location'));
        parse_str(parse_url($denied->headers->get('Location'), PHP_URL_QUERY), $error);
        $this->assertSame('access_denied', $error['error']);
        $this->assertSame(1, TenantAuthCode::count());
        $tenancy->setTenant($second);
        $this->assertSame(0, TenantAuthCode::count());
    }

    public function testDeviceApprovalAndCentralPollingCarryTheCapturedTenant(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $client = $this->app->make(ClientRepository::class)->createDeviceAuthorizationGrantClient('Device');
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $grants = $this->app->make(TenantAccessGrantManager::class);
        $grants->grant($user, $tenant);
        $tenancy->forgetTenant();
        $device = $this->post('/oauth/device/code', [
            'client_id' => $client->id, 'client_secret' => $client->plainSecret,
        ])->assertOk()->json();
        $this->assertStringEndsWith('/oauth/device', $device['verification_uri']);
        $code = TenantDeviceCode::sole();
        $this->assertSame($tenant->id, $code->tenant_id);
        $this->assertNull($tenancy->tenantKey());
        $entry = $this->get('/oauth/device?' . http_build_query([
            'user_code' => strtolower(implode('-', str_split($device['user_code'], 4))),
            'tenant' => 'other',
        ]))->assertStatus(303)->headers->get('Location');
        $this->assertStringContainsString('/owner/oauth/device/authorize?', $entry);
        $this->assertSame($code->getRawOriginal(), $code->fresh()->getRawOriginal());
        $this->actingAs($user, 'web');
        $consent = $this->get($entry)->assertOk()->json();
        $this->post('/owner/oauth/device/authorize', ['auth_token' => $consent['authToken']])
            ->assertRedirectToRoute('passport.device');
        $tenancy->setTenant(null);
        $exchange = [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'client_id' => $client->id,
            'client_secret' => $client->plainSecret,
            'device_code' => $device['device_code'],
        ];
        $grants->revoke($user, $tenant);
        $this->post('/oauth/token', $exchange)->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, TenantToken::count());
        $this->assertSame(0, TenantRefreshToken::count());
        $grants->grant($user, $tenant);
        $this->post('/oauth/token', $exchange)->assertOk();

        $this->assertSame($tenant->id, TenantToken::sole()->tenant_id);
        $this->assertSame($tenant->id, TenantRefreshToken::sole()->tenant_id);
        $this->assertNull($tenancy->tenantKey());
    }

    #[DefineEnvironment('useSharedClients')]
    public function testSharedDeviceClientsRequireATenantResolvedEndpoint(): void
    {
        $tenant = $this->tenant('owner');
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createDeviceAuthorizationGrantClient('Shared device');
        $client->grantTenantAccess($tenant);
        $parameters = ['client_id' => $client->id, 'client_secret' => $client->plainSecret];
        $this->post('/oauth/device/code', $parameters)->assertBadRequest()->assertJsonPath('error', 'unauthorized_client')
            ->assertJsonPath('hint', 'Shared clients must request device codes through a tenant-resolved endpoint.');
        $this->assertSame(0, TenantDeviceCode::count());
        $this->post('/owner/oauth/device/code', $parameters)->assertOk();
        $this->assertSame($tenant->id, TenantDeviceCode::sole()->tenant_id);
        $client->revokeTenantAccess($tenant);
        $this->post('/owner/oauth/device/code', $parameters)->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
        $this->assertSame(1, TenantDeviceCode::count());
    }

    public function testCentralDeviceCreationRejectsASuspendedClientOwner(): void
    {
        $tenant = $this->tenant('owner');
        $client = $this->app->make(TenancyManager::class)->forTenant($tenant, fn () => $this->app->make(ClientRepository::class)
            ->createDeviceAuthorizationGrantClient('Device'));
        $this->app->make(SuspendTenant::class)->handle($tenant);
        $this->post('/oauth/device/code', [
            'client_id' => $client->id, 'client_secret' => $client->plainSecret,
        ])->assertBadRequest()->assertJsonPath('error', 'unauthorized_client');
        $this->assertSame(0, TenantDeviceCode::count());
    }

    #[TestWith(['expired'])]
    #[TestWith(['suspended'])]
    public function testSharedDeviceEntryRejectsUnavailableCodesAndLimitsGuessing(string $reason): void
    {
        $tenant = $this->tenant('owner');
        $client = $this->app->make(TenancyManager::class)->forTenant($tenant, fn () => $this->app->make(ClientRepository::class)
            ->createDeviceAuthorizationGrantClient('Device'));
        $device = $this->post('/oauth/device/code', [
            'client_id' => $client->id, 'client_secret' => $client->plainSecret,
        ])->assertOk()->json();
        $code = TenantDeviceCode::sole();

        match ($reason) {
            'expired' => $code->update(['expires_at' => now()->subSecond()]),
            'suspended' => $this->app->make(SuspendTenant::class)->handle($tenant),
        };

        RateLimiter::for('passport-central', static fn (Request $request): Limit => Limit::perMinute(1)->by($request->ip()));
        $url = '/oauth/device?' . http_build_query(['user_code' => $device['user_code']]);
        $this->get($url)->assertRedirectToRoute('passport.device')->assertSessionHasErrors('user_code');
        $this->get($url)->assertTooManyRequests();
        $this->assertNull($code->fresh()->user_id);
    }

    /**
     * Select tenant-owned users for the central exchange scenario.
     */
    protected function tenantOwnedUsers(Application $app): void
    {
        $app->booting(fn () => $app->make('config')->set([
            'auth.providers.users.model' => TenantUser::class,
            'auth.passwords' => [],
        ]));
    }

    #[DefineEnvironment('tenantOwnedUsers')]
    public function testSharedExchangeResolvesTheSavedTenantOwnedUserAndRestoresContext(): void
    {
        Schema::table('users', static function (Blueprint $table): void {
            $table->tenantUuid();
        });
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $user = TenantUser::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'App',
            ['https://app.example/callback'],
        );
        $this->actingAs($user, 'web');
        $tenancy->forgetTenant();
        $consent = $this->get('/owner/oauth/authorize?' . http_build_query([
            'client_id' => $client->id, 'redirect_uri' => $client->redirect_uris[0], 'response_type' => 'code',
        ]))->assertOk()->json();
        $redirect = $this->post('/owner/oauth/authorize/consent', ['auth_token' => $consent['authToken']])->assertRedirect();
        parse_str(parse_url($redirect->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $tenancy->forgetTenant();
        $tokens = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'redirect_uri' => $client->redirect_uris[0],
            'code' => $parameters['code'],
        ])->assertOk()->json();
        $this->assertNull($tenancy->tenantKey());
        $this->assertSame($tenant->id, TenantToken::sole()->tenant_id);
        $tenancy->forTenant($tenant, fn () => $user->delete());
        $this->post('/oauth/token', [
            'grant_type' => 'refresh_token', 'client_id' => $client->id,
            'client_secret' => $client->plainSecret, 'refresh_token' => $tokens['refresh_token'],
        ])->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
        $this->assertNull($tenancy->tenantKey());
        $this->assertFalse(TenantRefreshToken::sole()->revoked);
        $this->assertSame(1, TenantToken::count());
    }

    #[DefineEnvironment('useSharedClients')]
    public function testAuthorizationRejectsNonMembersAtCaptureAndConsent(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Shared',
            ['https://app.example/callback'],
        );
        $client->grantTenantAccess($first);
        $client->grantTenantAccess($second);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $user->grantTenantAccess($first);

        $this->actingAs($user, 'web');
        $query = http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'response_type' => 'code',
        ]);

        // Non-member on second is rejected at captureAuthorization with no rows written.
        $denied = $this->get('/second/oauth/authorize?' . $query)->assertRedirect();
        parse_str(parse_url($denied->headers->get('Location'), PHP_URL_QUERY), $parameters);
        $this->assertSame('access_denied', $parameters['error']);
        $this->assertSame(0, TenantConsent::count());
        $this->assertSame(0, TenantAuthCode::count());

        // Member starts consent on first, then loses access before approval POST.
        $consent = $this->get('/first/oauth/authorize?' . $query)->assertOk()->json();
        $user->revokeTenantAccess($first);
        $this->post('/first/oauth/authorize/consent', ['auth_token' => $consent['authToken']])->assertNotFound();
        $this->assertSame(0, TenantConsent::count());
        $this->assertSame(0, TenantAuthCode::count());

        // Even when tenancy.access middleware is absent, the AuthorizationApproved listener still blocks issuance.
        $revoked = $this->withoutMiddleware(VerifyTenantAccess::class)
            ->post('/first/oauth/authorize/consent', ['auth_token' => $consent['authToken']])
            ->assertRedirect();
        parse_str(parse_url($revoked->headers->get('Location'), PHP_URL_QUERY), $revokedParameters);
        $this->assertSame('access_denied', $revokedParameters['error']);
        $this->assertSame(0, TenantConsent::count());
        $this->assertSame(0, TenantAuthCode::count());
    }

    #[DefineEnvironment('useSharedClients')]
    public function testSharedServerRoutesEnforceMembershipAllowAccountSwitchAndKeepCachedRouteParity(): void
    {
        Passport::accountSelectionView(static fn (array $parameters): array => $parameters);
        $router = $this->app->make(Router::class);
        $routes = $router->getRoutes();
        $this->assertContains('tenancy.session', $routes->getByName('tenancy.passport.authorizations.authorize')->gatherMiddleware());
        $this->assertContains('tenancy.access:optional', $routes->getByName('passport.authorizations.approve')->gatherMiddleware());
        $this->assertNotContains('tenancy.access:optional', $routes->getByName('passport.authorizations.account.switch')->gatherMiddleware());

        // Compile the real route collection to verify cached-route parity across shared and tenant endpoints.
        $router->setCompiledRoutes($routes->compile());

        config(['passport.issuer' => 'https://localhost']);
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        /** @var SharedClient $client */
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Shared',
            ['https://app.example/callback'],
        );
        $client->grantTenantAccess($first);
        $client->grantTenantAccess($second);
        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused', 'remember_token' => null]);
        $user->grantTenantAccess($first);

        $this->get('https://localhost/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('authorization_endpoint', 'https://localhost/oauth/authorize')
            ->assertJsonPath('token_endpoint', 'https://localhost/oauth/token');

        $this->actingAs($user, 'web');
        $query = http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'response_type' => 'code',
            'prompt' => 'select_account',
        ]);

        // Authenticated endpoints enforce tenant membership via tenancy.access:optional.
        $this->post('/second/oauth/token/refresh')->assertNotFound();

        $selection = $this->get('/second/oauth/authorize?' . $query)->assertOk()->json();
        $this->post('/second/oauth/authorize/account/continue', ['auth_token' => $selection['authToken']])
            ->assertNotFound();

        // Account switch omits tenancy.access so non-members can sign out cleanly.
        $switch = $this->post('/second/oauth/authorize/account/switch', ['auth_token' => $selection['authToken']])
            ->assertRedirect();
        $this->assertStringContainsString('/second/oauth/authorize/resume/', $switch->headers->get('Location'));
        $this->assertFalse(Auth::guard('web')->check());
    }

    #[TestWith([false, 'shared', false])]
    #[TestWith([true, 'shared', true])]
    #[TestWith([true, 'tenant', false])]
    public function testSharedServerRegistrationEndpointFollowsDynamicRegistrationAndClientLayout(
        bool $dynamicEnabled,
        string $clientLayout,
        bool $expectedEndpoint,
    ): void {
        config(['passport.issuer' => 'https://localhost']);
        $metadata = $this->getJson('https://localhost/.well-known/oauth-authorization-server')->assertOk();
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'External App',
            'redirect_uris' => ['https://app.example/callback'],
        ]);

        if ($expectedEndpoint) {
            $metadata->assertJsonPath('registration_endpoint', 'https://localhost/oauth/register');
            $response->assertCreated();
            $this->assertNotNull(SharedClient::find($response->json('client_id')));
        } else {
            $metadata->assertJsonMissingPath('registration_endpoint');
            $response->assertNotFound();
        }
    }
}

class PassportOAuthTestRoutesController
{
    /**
     * Render the test login endpoint.
     */
    public function loginForm(): string
    {
        return 'Login';
    }

    /**
     * Authenticate the requested test user.
     */
    public function login(Request $request): mixed
    {
        Auth::guard('web')->login(User::findOrFail($request->input('user_id')));

        return redirect()->intended();
    }

    /**
     * Redirect an organization selection to the tenant-scoped authorization route.
     */
    public function chooseOrganization(Request $request, TenantUrlGenerator $urls): mixed
    {
        $parameters = RequestParameters::fromRequest($request);
        $tenant = Tenant::where('slug', $parameters['organization'])->firstOrFail();
        unset($parameters['organization']);
        $name = 'tenancy.passport.authorizations.authorize';

        return redirect()->to(route($name, $urls->routeParameters($tenant, $name)) . '?' . RequestParameters::toQuery($parameters), 303);
    }
}

class PassportOrganizationChoice implements UnresolvedTenantHandler
{
    /**
     * Expose the application's organization-choice input without approving authorization.
     */
    public function handle(Request $request, ?DomainRole $role): mixed
    {
        return ['parameters' => RequestParameters::fromRequest($request), 'role' => $role->name];
    }
}
