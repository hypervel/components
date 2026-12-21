<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use DateInterval;
use Hypervel\Contracts\Auth\Middleware\AuthenticatesRequests;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\Http\Kernel as KernelContract;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Http\Request;
use Hypervel\Passport\Bridge\AccessTokenRepository;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Contracts\ServerSettingsResolver;
use Hypervel\Passport\Enums\AuthorizationApproval;
use Hypervel\Passport\Events\AuthorizationApproved;
use Hypervel\Passport\Events\AuthorizationUserResolved;
use Hypervel\Passport\Http\Middleware\CheckToken;
use Hypervel\Passport\Http\Middleware\EnsureClientIsResourceOwner;
use Hypervel\Passport\Integrations\Tenancy\Http\Middleware\AllowCredentialTenant;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantAuthCode;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantConsent;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantDeviceCode;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantPushedAuthorizationRequest;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshToken;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantRefreshTokenFamily;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantSigningKey;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantToken;
use Hypervel\Passport\Integrations\Tenancy\PassportTokenTenantSource;
use Hypervel\Passport\Integrations\Tenancy\TenantPassportServerSettings;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Passport\PushedAuthorizationRequest;
use Hypervel\Passport\SigningKey;
use Hypervel\Routing\Router;
use Hypervel\Sanctum\Integrations\Tenancy\SanctumTokenTenantSource;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Http\Middleware\ResolveTenantFromToken;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Tests\Passport\Tenancy\Fixtures\User;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_any;
use function array_search;
use function array_unshift;
use function json_encode;

class PassportRegistrationTest extends PassportTestCase
{
    // The provider combinations change which migrations run and which tables are tenant-owned.
    protected bool $migrateRefresh = true;

    /**
     * Exercise provider ordering and optional package combinations.
     */
    protected function getPackageProviders(Application $app): array
    {
        [$passportFirst, $passportPresent] = $this->providedData() ?: [true, true];
        $providers = [DomainParserServiceProvider::class, TenancyServiceProvider::class, SanctumServiceProvider::class];

        if ($passportPresent) {
            if ($passportFirst) {
                array_unshift($providers, PassportServiceProvider::class);
            } else {
                $providers[] = PassportServiceProvider::class;
            }
        }

        return $providers;
    }

    /**
     * Load Passport migrations only when Passport is registered.
     */
    protected function defineDatabaseMigrations(): void
    {
        if ($this->providedData()[1] ?? true) {
            parent::defineDatabaseMigrations();
        }
    }

    /**
     * Install application callbacks before tenancy composes its policies.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        Passport::inheritGrantAttributes(['custom_attribute']);
        Passport::authenticateAccessTokensUsing(static fn (): bool => true);
        $app->make(Dispatcher::class)->listen(AuthorizationUserResolved::class, static function (AuthorizationUserResolved $event): void {
            $event->attributes['custom_attribute'] = 'saved';
        });
        Passport::bindCookiesUsing(static fn (Request $request): ?string => $request->query('binding'));

        if ($this->providedData()[3] ?? false) {
            $app->make('config')->set([
                'passport.tenancy.servers' => 'tenant', 'passport.key_store' => 'database', 'cache.default' => 'file',
            ]);
            $app->singleton(ServerSettingsResolver::class, ApplicationPassportSettings::class);
        }

        if ($this->providedData()[2] ?? false) {
            $app->singleton(TokenTenantSource::class, static fn () => new class implements TokenTenantSource {
                /**
                 * Return the application's custom tenant source result.
                 */
                public function tenantKeyFromRequest(Request $request): ?string
                {
                    return 'custom';
                }
            });
        }
    }

    #[DataProvider('providerConfigurations')]
    public function testRegistrationAndCallbackComposition(bool $passportFirst, bool $passportPresent, bool $customSource, bool $customSettings): void
    {
        if ($customSource) {
            $this->assertTrue($this->app->bound(TokenTenantSource::class));
            $this->assertSame('custom', $this->app->make(TokenTenantSource::class)->tenantKeyFromRequest(Request::create('/')));
        } else {
            $this->assertFalse($this->app->bound(TokenTenantSource::class));
            $tagged = [...$this->app->tagged(TokenTenantSource::TAG)];
            $this->assertTrue(array_any($tagged, static fn (object $source): bool => $source instanceof SanctumTokenTenantSource));
            $this->assertSame(
                $passportPresent,
                array_any($tagged, static fn (object $source): bool => $source instanceof PassportTokenTenantSource),
            );
        }

        if (! $passportPresent) {
            $this->assertSame(['custom_attribute'], Passport::inheritedGrantAttributes());

            return;
        }

        $this->assertSame(TenantClient::class, Passport::clientModel());
        $this->assertSame(TenantToken::class, Passport::tokenModel());
        $this->assertSame(TenantAuthCode::class, Passport::authCodeModel());
        $this->assertSame(TenantDeviceCode::class, Passport::deviceCodeModel());
        $this->assertSame(TenantRefreshToken::class, Passport::refreshTokenModel());
        $this->assertSame(TenantRefreshTokenFamily::class, Passport::refreshTokenFamilyModel());
        $this->assertSame(TenantConsent::class, Passport::consentModel());
        $this->assertSame(
            $customSettings ? TenantSigningKey::class : SigningKey::class,
            Passport::signingKeyModel(),
        );
        $this->assertSame(
            $customSettings ? TenantPushedAuthorizationRequest::class : PushedAuthorizationRequest::class,
            Passport::pushedAuthorizationRequestModel(),
        );

        $this->assertSame(
            AllowCredentialTenant::class,
            $this->app->make(Router::class)->getMiddleware()['tenancy.credential-tenant'] ?? null,
        );
        $priority = $this->app->make(KernelContract::class)->getMiddlewarePriority();
        $this->assertLessThan(
            array_search(AuthenticatesRequests::class, $priority, true),
            array_search(AllowCredentialTenant::class, $priority, true),
        );
        $this->assertLessThan(
            array_search(ResolveTenantFromToken::class, $priority, true),
            array_search(EnsureClientIsResourceOwner::class, $priority, true),
        );
        $this->assertFalse(array_search(CheckToken::class, $priority, true));

        $tenant = $this->tenant('owner');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        if ($customSettings) {
            $this->assertInstanceOf(ApplicationPassportSettings::class, $this->app->make(ServerSettingsResolver::class));
        }
        $this->assertSame(['tenant_id', 'custom_attribute'], Passport::inheritedGrantAttributes());
        $this->assertFalse(Passport::tenancyIntegration()->allowsAccessToken(new TenantToken(['tenant_id' => $tenant->id]), false));
        $other = $this->tenant('other');
        $otherToken = $this->app->make(TenancyManager::class)->forTenant($other, function (): TenantToken {
            $otherClient = $this->app->make(ClientRepository::class)->createClientCredentialsGrantClient('Other');

            return TenantToken::create([
                'id' => 'token-revoked-check',
                'client_id' => $otherClient->id,
                'scopes' => [],
                'revoked' => false,
            ]);
        });
        $this->assertTrue($this->app->make(AccessTokenRepository::class)->isAccessTokenRevoked($otherToken->id));

        $user = User::create(['name' => 'Taylor', 'email' => 'taylor@example.com', 'password' => 'unused']);
        $user->grantTenantAccess($tenant);
        $request = Request::create('/');
        $event = new AuthorizationUserResolved($request, [], $user, 'users', 'web', new TenantClient, [], new AuthorizationRequest);
        $this->app->make(Dispatcher::class)->dispatch($event);
        $this->assertSame([
            'custom_attribute' => 'saved', 'tenant_id' => $tenant->id,
        ], $event->attributes);
        foreach (['PT10M', null, 'PT0S'] as $duration) {
            $tenant->settings = ['passport' => ['remember_consent_for' => $duration]];
            $this->app->make(Dispatcher::class)->dispatch($event);
            $this->assertEquals($duration === null ? null : new DateInterval($duration), $event->rememberConsentFor);
        }
        $this->assertSame(json_encode([$tenant->id, null]), Passport::cookieBinding($request));
        $request = Request::create('/?binding=');
        $this->assertSame(json_encode([$tenant->id, '']), Passport::cookieBinding($request));

        $approval = new AuthorizationApproved(
            $request,
            [],
            $event->user,
            'users',
            'web',
            $event->client,
            'authorization_code',
            AuthorizationApproval::Prompt,
            [],
            [],
            $event->attributes,
        );
        $this->app->make(Dispatcher::class)->dispatch($approval);
        $this->app->make(TenancyManager::class)->setTenant($other);
        $this->expectException(OAuthServerException::class);
        $this->app->make(Dispatcher::class)->dispatch($approval);
    }

    /**
     * Cover provider ordering, custom bindings and operation without Passport loaded.
     */
    public static function providerConfigurations(): array
    {
        return [
            'Passport first with Sanctum' => [true, true, false, false],
            'Tenancy first with custom bindings' => [false, true, true, true],
            'Sanctum without Passport' => [false, false, false, false],
        ];
    }

    public function testLateApplicationCallbacksCannotBypassTenancyChecks(): void
    {
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $tenancy = $this->app->make(TenancyManager::class);
        $clients = $this->app->make(ClientRepository::class);

        $ownerClient = $tenancy->forTenant($owner, fn () => $clients->createClientCredentialsGrantClient('Owner'));
        $otherClient = $tenancy->forTenant($other, fn () => $clients->createClientCredentialsGrantClient('Other'));
        $otherToken = $tenancy->forTenant($other, static fn () => TenantToken::create([
            'id' => 'late-callback-token',
            'client_id' => $otherClient->id,
            'scopes' => [],
            'revoked' => false,
        ]));

        // Register callbacks after provider boot to prove tenancy stays independent of setter order.
        Passport::authenticateClientsUsing(static fn (): bool => true);
        Passport::authenticateAccessTokensUsing(static fn (): bool => true);
        Passport::inheritGrantAttributes(['late_attribute']);
        Passport::bindCookiesUsing(static fn (Request $request): ?string => $request->query('late'));

        $tenancy->setTenant($owner);
        $this->assertNotNull($clients->findActive($ownerClient->id));
        $this->assertNull($clients->findActive($otherClient->id));
        $this->assertTrue($this->app->make(AccessTokenRepository::class)->isAccessTokenRevoked($otherToken->id));
        $this->assertSame(['tenant_id', 'late_attribute'], Passport::inheritedGrantAttributes());
        $this->assertSame(json_encode([$owner->id, 'ctx']), Passport::cookieBinding(Request::create('/?late=ctx')));

        Passport::authenticateClientsUsing(static fn (): bool => false);
        $this->assertNull($clients->findActive($ownerClient->id));
    }

    /**
     * Select a custom Passport token model before provider boot runs.
     */
    protected function useCustomTokenModel(Application $app): void
    {
        Passport::useTokenModel(CustomPassportTenantToken::class);
    }

    #[DefineEnvironment('useCustomTokenModel')]
    public function testCustomPassportModelsRegisteredBeforeBootArePreserved(): void
    {
        $this->assertSame(CustomPassportTenantToken::class, Passport::tokenModel());
        $this->assertSame(TenantClient::class, Passport::clientModel());
        $this->assertSame(TenantConsent::class, Passport::consentModel());
    }
}

class CustomPassportTenantToken extends TenantToken
{
}

class ApplicationPassportSettings extends TenantPassportServerSettings
{
}
