<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use DateInterval;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\Http\Request;
use Hypervel\Passport\Contracts\ServerSettingsResolver;
use Hypervel\Passport\Enums\AuthorizationApproval;
use Hypervel\Passport\Events\AuthorizationApproved;
use Hypervel\Passport\Events\AuthorizationUserResolved;
use Hypervel\Passport\Passport;
use Hypervel\Passport\PassportServiceProvider;
use Hypervel\Sanctum\Integrations\Tenancy\SanctumTokenTenantSource;
use Hypervel\Sanctum\Sanctum;
use Hypervel\Sanctum\SanctumServiceProvider;
use Hypervel\Tenancy\Contracts\TokenTenantSource;
use Hypervel\Tenancy\Integrations\Passport\PassportTokenTenantSource;
use Hypervel\Tenancy\Integrations\Passport\TenantPassportServerSettings;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenancyServiceProvider;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Client;
use Hypervel\Tests\Tenancy\Fixtures\Passport\PushedAuthorizationRequest;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SanctumToken;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SigningKey;
use Hypervel\Tests\Tenancy\Fixtures\Passport\Token;
use Hypervel\Tests\Tenancy\Fixtures\Passport\User;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_any;
use function array_unshift;
use function json_encode;

class PassportRegistrationTest extends PassportTestCase
{
    /**
     * Exercise provider ordering and optional package combinations.
     */
    protected function getPackageProviders(Application $app): array
    {
        [$passportFirst, $passportPresent] = $this->providedData();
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
        if ($this->providedData()[1]) {
            parent::defineDatabaseMigrations();
        }
    }

    /**
     * Install application callbacks before tenancy composes its policies.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        Sanctum::usePersonalAccessTokenModel(SanctumToken::class);
        Passport::inheritGrantAttributes(['custom_attribute']);
        Passport::authenticateAccessTokensUsing(static fn (): bool => true);
        $app->make(Dispatcher::class)->listen(AuthorizationUserResolved::class, static function (AuthorizationUserResolved $event): void {
            $event->attributes['custom_attribute'] = 'saved';
        });
        Passport::bindCookiesUsing(static fn (Request $request): ?string => $request->query('binding'));

        if ($this->providedData()[3]) {
            $app->make('config')->set([
                'passport.tenancy.servers' => 'tenant', 'passport.key_store' => 'database', 'cache.default' => 'file',
            ]);
            Passport::useSigningKeyModel(SigningKey::class);
            Passport::usePushedAuthorizationRequestModel(PushedAuthorizationRequest::class);
            $app->singleton(ServerSettingsResolver::class, ApplicationPassportSettings::class);
        }

        if ($this->providedData()[2]) {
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
            $this->assertSame(['custom_attribute'], Passport::$inheritedGrantAttributes);

            return;
        }

        $tenant = $this->tenant('owner');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        if ($customSettings) {
            $this->assertInstanceOf(ApplicationPassportSettings::class, $this->app->make(ServerSettingsResolver::class));
        }
        $this->assertSame(['custom_attribute', 'tenant_id'], Passport::$inheritedGrantAttributes);
        $this->assertFalse((Passport::$accessTokenAuthenticationCallback)(new Token(['tenant_id' => $tenant->id]), false));
        $request = Request::create('/');
        $event = new AuthorizationUserResolved($request, [], new User, 'users', 'web', new Client, [], new AuthorizationRequest);
        $this->app->make(Dispatcher::class)->dispatch($event);
        $this->assertSame([
            'custom_attribute' => 'saved', 'tenant_id' => $tenant->id,
        ], $event->attributes);
        foreach (['PT10M', null, 'PT0S'] as $duration) {
            $tenant->settings = ['passport' => ['remember_consent_for' => $duration]];
            $this->app->make(Dispatcher::class)->dispatch($event);
            $this->assertEquals($duration === null ? null : new DateInterval($duration), $event->rememberConsentFor);
        }
        $this->assertSame(json_encode([$tenant->id, null]), (Passport::$cookieBindingCallback)($request));
        $request = Request::create('/?binding=');
        $this->assertSame(json_encode([$tenant->id, '']), (Passport::$cookieBindingCallback)($request));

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
        $this->app->make(TenancyManager::class)->setTenant($this->tenant('other'));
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
}

class ApplicationPassportSettings extends TenantPassportServerSettings
{
}
