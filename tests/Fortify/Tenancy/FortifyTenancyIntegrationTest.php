<?php

declare(strict_types=1);

namespace Hypervel\Tests\Fortify\Tenancy;

use Carbon\FactoryImmutable;
use Hypervel\Auth\Authenticatable;
use Hypervel\Auth\Events\Failed;
use Hypervel\Auth\Events\Registered;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Fortify\Contracts\CreatesNewUsers;
use Hypervel\Fortify\Contracts\TwoFactorAuthenticationUser;
use Hypervel\Fortify\Contracts\UpdatesUserProfileInformation;
use Hypervel\Fortify\Features;
use Hypervel\Fortify\Fortify;
use Hypervel\Fortify\FortifyServiceProvider;
use Hypervel\Fortify\LoginRateLimiter;
use Hypervel\Fortify\TwoFactorAuthenticatable;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\PasskeyAuthenticatable;
use Hypervel\Passkeys\Passkeys;
use Hypervel\Passkeys\PasskeysServiceProvider;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Hash;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\TestCase;
use OTPHP\TOTP;
use RuntimeException;

use function base64_encode;
use function dirname;
use function in_array;
use function json_encode;
use function str_repeat;
use function time;

#[WithConfig('database.default', 'testing')]
class FortifyTenancyIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            PasskeysServiceProvider::class,
            FortifyServiceProvider::class,
        ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $providers = $config->array('auth.providers');
        $providers['fortify-tenancy-users'] = [
            'driver' => 'eloquent',
            'model' => FortifyTenantMemberUser::class,
        ];

        $config->set([
            'app.key' => 'base64:' . base64_encode(str_repeat('f', 32)),
            'app.url' => 'https://central.example.test',
            'auth.defaults.guard' => 'web',
            'auth.guards.web' => ['driver' => 'session', 'provider' => 'fortify-tenancy-users'],
            'auth.providers' => $providers,
            'fortify.features' => [
                Features::registration(),
                Features::updateProfileInformation(),
                Features::twoFactorAuthentication(),
                Features::passkeys(),
            ],
            'tenancy.surfaces.central' => ['central.example.test'],
            'tenancy.surfaces.landlord' => ['admin.landlord.test'],
        ]);
    }

    protected function setUpInCoroutine(): void
    {
        $migration = require __DIR__ . '/../../../src/passkeys/database/migrations/2024_01_01_000000_create_passkeys_table.php';
        $migration->up();

        Schema::create('fortify_tenant_member_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->json('tenant_ids')->nullable();
        });
    }

    public function testStockLoginAndCustomAuthenticateUsingEnforceMembershipPreSession(): void
    {
        [$tenantA, $tenantB] = $this->createTwoTenantsWithDomains();

        $user = FortifyTenantMemberUser::create([
            'name' => 'Member',
            'email' => 'member@example.test',
            'password' => Hash::make('secret'),
            'tenant_ids' => [$tenantA->id],
        ]);

        // Non-member on Tenant B fails pre-session with no session established.
        $this->postJson('https://beta.example.test/login', [
            'email' => 'member@example.test',
            'password' => 'secret',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertGuest('web');

        // Member on Tenant A succeeds and binds the session to Tenant A.
        $this->postJson('https://alpha.example.test/login', [
            'email' => 'member@example.test',
            'password' => 'secret',
        ])->assertOk()
            ->assertSessionHas('_tenancy.binding.v1.web', $tenantA->id);
        $this->assertAuthenticatedAs($user, 'web');

        $this->postJson('https://alpha.example.test/logout')->assertNoContent();
        $this->assertGuest('web');

        // Central login works without tenant membership.
        $this->postJson('https://central.example.test/login', [
            'email' => 'member@example.test',
            'password' => 'secret',
        ])->assertOk();
        $this->assertAuthenticatedAs($user, 'web');

        $this->postJson('https://central.example.test/logout')->assertNoContent();
        $this->assertGuest('web');

        // Custom authenticateUsing callback still fails closed for non-members on B.
        Fortify::authenticateUsing(static function (Request $request): ?FortifyTenantMemberUser {
            $candidate = FortifyTenantMemberUser::where('email', $request->input('email'))->first();

            return $candidate instanceof FortifyTenantMemberUser && Hash::check((string) $request->input('password'), $candidate->password)
                ? $candidate
                : null;
        });

        Event::fake([Failed::class]);

        $this->postJson('https://beta.example.test/login', [
            'email' => 'member@example.test',
            'password' => 'secret',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertGuest('web');
        Event::assertDispatched(Failed::class);

        $this->postJson('https://alpha.example.test/login', [
            'email' => 'member@example.test',
            'password' => 'secret',
        ])->assertOk();
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function testAuthenticatedManagementRoutesEnforceTenantAccessWhileLogoutRemainsAccessible(): void
    {
        [$tenantA, $tenantB] = $this->createTwoTenantsWithDomains();

        $user = FortifyTenantMemberUser::create([
            'name' => 'Member',
            'email' => 'member@example.test',
            'password' => Hash::make('secret'),
            'tenant_ids' => [$tenantA->id],
        ]);

        $profileUpdates = 0;
        $this->app->instance(
            UpdatesUserProfileInformation::class,
            new class($profileUpdates) implements UpdatesUserProfileInformation {
                public function __construct(private int &$count)
                {
                }

                public function update(mixed $user, array $input): void
                {
                    ++$this->count;
                }
            },
        );

        // Shared platform cookie mode: member of A is denied management routes on B,
        // allowed on A and central, and can still log out on B.
        config(['tenancy.session.mode' => 'shared']);
        $denialStatus = config()->integer('tenancy.access_denial_status');

        $this->actingAs($user, 'web')
            ->putJson('https://beta.example.test/user/profile-information', ['name' => 'Nope'])
            ->assertStatus($denialStatus);
        $this->assertSame(0, $profileUpdates);

        $this->actingAs($user, 'web')
            ->withSession(['auth.password_confirmed_at' => time()])
            ->getJson('https://beta.example.test/user/passkeys/options')
            ->assertStatus($denialStatus);

        $this->actingAs($user, 'web')
            ->putJson('https://alpha.example.test/user/profile-information', ['name' => 'Allowed A'])
            ->assertOk();
        $this->assertSame(1, $profileUpdates);

        $this->actingAs($user, 'web')
            ->putJson('https://central.example.test/user/profile-information', ['name' => 'Allowed Central'])
            ->assertOk();
        $this->assertSame(2, $profileUpdates);

        $this->actingAs($user, 'web')
            ->postJson('https://beta.example.test/logout')
            ->assertNoContent();
        $this->assertGuest('web');

        // Strict isolated mode: revoking membership blocks management routes on A, while logout still works.
        config(['tenancy.session.mode' => 'strict']);
        $this->postJson('https://alpha.example.test/login', [
            'email' => 'member@example.test',
            'password' => 'secret',
        ])->assertOk();

        $user->update(['tenant_ids' => []]);
        Auth::guard('web')->forgetUser();

        $this->putJson('https://alpha.example.test/user/profile-information', ['name' => 'Revoked'])
            ->assertStatus($denialStatus);
        $this->assertSame(2, $profileUpdates);

        $this->postJson('https://alpha.example.test/logout')
            ->assertNoContent();
        $this->assertGuest('web');
    }

    public function testTwoFactorChallengeBindsTenantBlocksCrossBoundaryAndPreservesRecoveryCodesOnRevocation(): void
    {
        [$tenantA, $tenantB] = $this->createTwoTenantsWithDomains();
        Fortify::twoFactorChallengeView(static fn (): string => 'two-factor-view');

        $secret = TOTP::generate(new FactoryImmutable)->getSecret();
        $validCode = TOTP::createFromSecret($secret, new FactoryImmutable)->now();
        $recoveryCodes = ['recovery-one', 'recovery-two'];

        $user = FortifyTenantMemberUser::create([
            'name' => 'TwoFactor Member',
            'email' => '2fa@example.test',
            'password' => Hash::make('secret'),
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode($recoveryCodes)),
            'tenant_ids' => [$tenantA->id],
        ]);

        // Challenge start rejects non-member on B before storing any challenge keys.
        $this->postJson('https://beta.example.test/login', [
            'email' => '2fa@example.test',
            'password' => 'secret',
        ])->assertStatus(422)
            ->assertSessionMissing('login.id')
            ->assertSessionMissing('login.guard')
            ->assertSessionMissing('login.tenant');

        // Challenge start on A stores login.tenant = A.
        $this->postJson('https://alpha.example.test/login', [
            'email' => '2fa@example.test',
            'password' => 'secret',
        ])->assertOk()
            ->assertJson(['two_factor' => true])
            ->assertSessionHas('login.id', $user->id)
            ->assertSessionHas('login.guard', 'web')
            ->assertSessionHas('login.tenant', $tenantA->id);

        // Cross-boundary completion fails across A -> B, A -> central, and central -> A
        // (and GET /two-factor-challenge rejects without hydrating the user).
        config(['tenancy.session.mode' => 'shared']);

        foreach ([
            ['https://beta.example.test', $tenantA->id],
            ['https://central.example.test', $tenantA->id],
            ['https://alpha.example.test', null],
        ] as [$host, $challengeTenant]) {
            $session = [
                'login.id' => $user->id,
                'login.guard' => 'web',
                'login.tenant' => $challengeTenant,
                'login.remember' => false,
            ];

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->withSession($session)
                ->get("{$host}/two-factor-challenge")
                ->assertRedirect();
            $queries = DB::getQueryLog();
            DB::disableQueryLog();

            foreach ($queries as $entry) {
                $this->assertStringNotContainsString('fortify_tenant_member_users', $entry['query']);
            }

            $this->withSession($session)
                ->postJson("{$host}/two-factor-challenge", ['one_time_password' => $validCode])
                ->assertStatus(422);
            $this->assertGuest('web');
        }

        // Revoking membership in A denies both recovery-code and TOTP completion without consuming recovery codes.
        $user->update(['tenant_ids' => []]);

        $tenantASession = [
            'login.id' => $user->id,
            'login.guard' => 'web',
            'login.tenant' => $tenantA->id,
            'login.remember' => false,
        ];

        $this->withSession($tenantASession)
            ->postJson('https://alpha.example.test/two-factor-challenge', ['recovery_code' => 'recovery-one'])
            ->assertStatus(422);
        $this->assertGuest('web');
        $this->assertSame($recoveryCodes, $user->fresh()->recoveryCodes());

        $this->withSession($tenantASession)
            ->postJson('https://alpha.example.test/two-factor-challenge', ['one_time_password' => $validCode])
            ->assertStatus(422);
        $this->assertGuest('web');

        // Restoring membership allows TOTP and recovery-code completion on A and clears login.tenant.
        $user->update(['tenant_ids' => [$tenantA->id]]);

        $this->withSession($tenantASession)
            ->postJson('https://alpha.example.test/two-factor-challenge', ['one_time_password' => $validCode])
            ->assertNoContent()
            ->assertSessionMissing('login.id')
            ->assertSessionMissing('login.guard')
            ->assertSessionMissing('login.tenant');
        $this->assertAuthenticatedAs($user, 'web');

        $this->postJson('https://alpha.example.test/logout')->assertNoContent();
        $this->assertGuest('web');

        $this->withSession($tenantASession)
            ->postJson('https://alpha.example.test/two-factor-challenge', ['recovery_code' => 'recovery-one'])
            ->assertNoContent()
            ->assertSessionMissing('login.id')
            ->assertSessionMissing('login.guard')
            ->assertSessionMissing('login.tenant');
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotContains('recovery-one', $user->fresh()->recoveryCodes());
    }

    public function testRegistrationSkipsAutoLoginWithoutTenantMembershipAndAuthenticatesWhenEligible(): void
    {
        [$tenantA] = $this->createTwoTenantsWithDomains();

        Event::fake([Registered::class]);

        // Non-member created on Tenant A dispatches Registered but stays guest.
        $nonMember = FortifyTenantMemberUser::create([
            'name' => 'NonMember',
            'email' => 'nonmember@example.test',
            'password' => Hash::make('secret'),
            'tenant_ids' => [],
        ]);
        $this->bindCreator($nonMember);

        $this->postJson('https://alpha.example.test/register', [
            'email' => 'nonmember@example.test',
            'password' => 'secret',
        ])->assertCreated();
        $this->assertGuest('web');
        Event::assertDispatched(Registered::class, static fn (Registered $event): bool => $event->user->getAuthIdentifier() === $nonMember->id);

        // Member created on Tenant A logs in normally.
        $member = FortifyTenantMemberUser::create([
            'name' => 'Member',
            'email' => 'member@example.test',
            'password' => Hash::make('secret'),
            'tenant_ids' => [$tenantA->id],
        ]);
        $this->bindCreator($member);

        $this->postJson('https://alpha.example.test/register', [
            'email' => 'member@example.test',
            'password' => 'secret',
        ])->assertCreated();
        $this->assertAuthenticatedAs($member, 'web');

        $this->postJson('https://alpha.example.test/logout')->assertNoContent();
        $this->assertGuest('web');

        // Central registration logs in even with no tenant memberships.
        $this->bindCreator($nonMember);

        $this->postJson('https://central.example.test/register', [
            'email' => 'nonmember@example.test',
            'password' => 'secret',
        ])->assertCreated();
        $this->assertAuthenticatedAs($nonMember, 'web');
    }

    public function testLoginRateLimiterPartitionsAttemptsAndClearsPerTenant(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);
        $tenancy = $this->app->make(TenancyManager::class);
        $limiter = $this->app->make(LoginRateLimiter::class);

        $makeRequest = static fn (): Request => Request::create(
            '/login',
            'POST',
            ['email' => 'same@example.test'],
            server: ['REMOTE_ADDR' => '198.51.100.10'],
        );

        $tenancy->forTenant($tenantA, static function () use ($limiter, $makeRequest): void {
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                $limiter->increment($makeRequest());
            }
        });

        $this->assertTrue($tenancy->forTenant($tenantA, static fn (): bool => $limiter->tooManyAttempts($makeRequest())));
        $this->assertSame(5, $tenancy->forTenant($tenantA, static fn (): int => $limiter->attempts($makeRequest())));

        $this->assertFalse($tenancy->forTenant($tenantB, static fn (): bool => $limiter->tooManyAttempts($makeRequest())));
        $this->assertSame(0, $tenancy->forTenant($tenantB, static fn (): int => $limiter->attempts($makeRequest())));
        $this->assertFalse($limiter->tooManyAttempts($makeRequest()));
        $this->assertSame(0, $limiter->attempts($makeRequest()));

        $tenancy->forTenant($tenantB, static fn () => $limiter->increment($makeRequest()));
        $tenancy->forTenant($tenantA, static fn () => $limiter->clear($makeRequest()));

        $this->assertSame(0, $tenancy->forTenant($tenantA, static fn (): int => $limiter->attempts($makeRequest())));
        $this->assertSame(1, $tenancy->forTenant($tenantB, static fn (): int => $limiter->attempts($makeRequest())));
    }

    #[WithConfig('passkeys.relying_party_id', 'explicit.passkeys.test')]
    #[WithConfig('passkeys.allowed_origins', ['https://explicit.passkeys.test'])]
    #[WithConfig('fortify.passkeys.relying_party_id', null)]
    #[WithConfig('fortify.passkeys.allowed_origins', null)]
    public function testUnsetFortifyPasskeysConfigDoesNotClobberExplicitPasskeysConfigAndMatchesStub(): void
    {
        $this->assertSame('explicit.passkeys.test', config('passkeys.relying_party_id'));
        $this->assertSame(['https://explicit.passkeys.test'], config('passkeys.allowed_origins'));
        $this->assertSame('explicit.passkeys.test', Passkeys::relyingPartyId());
        $this->assertSame(['https://explicit.passkeys.test'], Passkeys::allowedOrigins());

        $this->unsetEnvironmentValue('PASSKEYS_RELYING_PARTY_ID');
        $this->unsetEnvironmentValue('PASSKEYS_ALLOWED_ORIGINS');

        $packageConfig = require dirname(__DIR__, 3) . '/src/fortify/config/fortify.php';
        $stubConfig = require dirname(__DIR__, 3) . '/src/fortify/stubs/fortify.php';

        $this->assertNull($packageConfig['passkeys']['relying_party_id']);
        $this->assertNull($packageConfig['passkeys']['allowed_origins']);
        $this->assertNull($stubConfig['passkeys']['relying_party_id']);
        $this->assertNull($stubConfig['passkeys']['allowed_origins']);
    }

    #[WithConfig('fortify.passkeys.allowed_origins', [])]
    public function testExplicitEmptyFortifyAllowedOriginsDeniesEvenOnResolvedTenantDomain(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenancy = $this->app->make(TenancyManager::class);
        $roles = $this->app->make(DomainRoleRegistry::class);

        RequestContext::set(Request::create('https://alpha.example.test/passkeys/login'));
        $tenancy->establish(new ResolutionOutcome(
            tenant: $tenantA,
            resolver: 'domain',
            role: $roles->get('app'),
            domain: new DomainRecord(
                tenantKey: $tenantA->id,
                hostname: 'alpha.example.test',
                role: 'app',
                isPrimary: true,
                canonicalBehavior: DomainCanonicalBehavior::Serve,
            ),
        ));

        $this->assertSame([], config('passkeys.allowed_origins'));
        $this->assertFalse(Passkeys::hasDynamicAllowedOrigins());
        $this->assertThrows(
            static fn (): array => Passkeys::allowedOrigins(),
            RuntimeException::class,
            'At least one passkey allowed origin must be configured.',
        );
    }

    #[DefineEnvironment('withPathTenancyFortify')]
    public function testStockFortifyRoutesWorkUnderPathTenancyWithPrefixAndMiddlewareConfig(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);

        Route::middleware(['web', 'tenant.app'])
            ->prefix('{tenant}')
            ->group(static function (): void {
                Route::get('/dashboard', static fn (): string => 'dashboard')
                    ->middleware('auth')
                    ->name('dashboard');
            });
        Route::getRoutes()->refreshNameLookups();

        $profileUpdates = 0;
        $this->app->instance(
            UpdatesUserProfileInformation::class,
            new class($profileUpdates) implements UpdatesUserProfileInformation {
                public function __construct(private int &$count)
                {
                }

                public function update(mixed $user, array $input): void
                {
                    ++$this->count;
                }
            },
        );

        $user = FortifyTenantMemberUser::create([
            'name' => 'Path Member',
            'email' => 'path-member@example.test',
            'password' => Hash::make('secret'),
            'tenant_ids' => [$tenantA->id],
        ]);

        // Protected tenant route redirects guests to /{tenant}/login.
        $this->get('https://central.example.test/alpha/dashboard')
            ->assertRedirect('https://central.example.test/alpha/login');
        session()->forget('url.intended');

        // Non-member login on Tenant B fails pre-session.
        $this->post('https://central.example.test/beta/login', [
            'email' => 'path-member@example.test',
            'password' => 'secret',
        ])->assertSessionHasErrors('email');
        $this->assertGuest('web');

        // Member login on Tenant A binds session and redirects to /{tenant}/dashboard.
        $this->post('https://central.example.test/alpha/login', [
            'email' => 'path-member@example.test',
            'password' => 'secret',
        ])->assertRedirect('https://central.example.test/alpha/dashboard')
            ->assertSessionHas('_tenancy.binding.v1.web', $tenantA->id);
        $this->assertAuthenticatedAs($user, 'web');

        // Profile update, password confirmation, and parameterized passkey delete.
        $this->putJson('https://central.example.test/alpha/user/profile-information', ['name' => 'Updated'])
            ->assertOk();
        $this->assertSame(1, $profileUpdates);

        $passkey = $user->passkeys()->create([
            'name' => 'Laptop',
            'credential_id' => 'cGF0aC1rZXk',
            'credential' => ['id' => 'cGF0aC1rZXk'],
        ]);
        $this->postJson('https://central.example.test/alpha/user/confirm-password', ['password' => 'secret'])
            ->assertCreated();
        $this->deleteJson("https://central.example.test/alpha/user/passkeys/{$passkey->getKey()}")
            ->assertOk();
        $this->assertDatabaseMissing('passkeys', ['id' => $passkey->getKey()]);

        // Revoked member is denied management routes while logout still succeeds.
        $user->update(['tenant_ids' => []]);
        Auth::guard('web')->forgetUser();

        $this->putJson('https://central.example.test/alpha/user/profile-information', ['name' => 'Revoked'])
            ->assertStatus(config()->integer('tenancy.access_denial_status'));
        $this->assertSame(1, $profileUpdates);

        $this->post('https://central.example.test/alpha/logout')
            ->assertRedirect('/');
        $this->assertGuest('web');

        // Two-factor login redirects to /{tenant}/two-factor-challenge.
        $user->update([
            'tenant_ids' => [$tenantA->id],
            'two_factor_secret' => encrypt(TOTP::generate(new FactoryImmutable)->getSecret()),
        ]);

        $this->post('https://central.example.test/alpha/login', [
            'email' => 'path-member@example.test',
            'password' => 'secret',
        ])->assertRedirect('https://central.example.test/alpha/two-factor-challenge')
            ->assertSessionHas('login.tenant', $tenantA->id);
    }

    #[DefineEnvironment('withCustomFortifyGuard')]
    public function testCustomFortifyGuardBindsItsOwnTenantSession(): void
    {
        [$tenantA] = $this->createTwoTenantsWithDomains();

        FortifyTenantMemberUser::create([
            'name' => 'Admin Member',
            'email' => 'admin-member@example.test',
            'password' => Hash::make('secret'),
            'tenant_ids' => [$tenantA->id],
        ]);

        $this->postJson('https://alpha.example.test/login', [
            'email' => 'admin-member@example.test',
            'password' => 'secret',
        ])->assertOk()
            ->assertSessionHas('_tenancy.binding.v1.members', $tenantA->id)
            ->assertSessionMissing('_tenancy.binding.v1.web');
    }

    protected function withPathTenancyFortify(Application $app): void
    {
        $app->make('config')->set([
            'tenancy.roles.app.resolver' => 'path',
            'tenancy.urls.origin_role' => null,
            'fortify.prefix' => '{tenant}',
            'fortify.middleware' => ['web', 'tenancy.resolve:app', 'tenancy.cors'],
        ]);
    }

    protected function withCustomFortifyGuard(Application $app): void
    {
        $app->make('config')->set([
            'auth.guards.members' => ['driver' => 'session', 'provider' => 'fortify-tenancy-users'],
            'fortify.guard' => 'members',
        ]);
    }

    /**
     * @return array{0: Tenant, 1: Tenant}
     */
    private function createTwoTenantsWithDomains(): array
    {
        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);
        $tenancy = $this->app->make(TenancyManager::class);

        foreach ([[$tenantA, 'alpha.example.test'], [$tenantB, 'beta.example.test']] as [$tenant, $host]) {
            $tenancy->forTenant($tenant, static fn () => TenantDomain::factory()
                ->type('app')->primary()->verified()->validated()->activated()
                ->create(['domain' => $host]));
        }

        return [$tenantA, $tenantB];
    }

    private function bindCreator(FortifyTenantMemberUser $user): void
    {
        $this->app->instance(
            CreatesNewUsers::class,
            new class($user) implements CreatesNewUsers {
                public function __construct(private FortifyTenantMemberUser $user)
                {
                }

                public function create(array $input): FortifyTenantMemberUser
                {
                    return $this->user;
                }
            },
        );
    }
}

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property ?string $two_factor_secret
 * @property ?string $two_factor_recovery_codes
 * @property array<int, string> $tenant_ids
 */
class FortifyTenantMemberUser extends Model implements AuthenticatableContract, HasTenantAccess, PasskeyUser, TwoFactorAuthenticationUser
{
    use Authenticatable;
    use HasUuids;
    use PasskeyAuthenticatable;
    use TwoFactorAuthenticatable;

    protected ?string $table = 'fortify_tenant_member_users';

    protected array $fillable = [
        'name',
        'email',
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'tenant_ids',
    ];

    protected array $casts = [
        'tenant_ids' => 'array',
    ];

    public bool $timestamps = false;

    /**
     * Disable remember tokens for tenant members.
     */
    public function getRememberTokenName(): string
    {
        return '';
    }

    public function belongsToTenant(TenantContract|string $tenant): bool
    {
        $key = $tenant instanceof TenantContract ? $tenant->getTenantKey() : $tenant;

        return in_array($key, $this->tenant_ids ?? [], true);
    }
}
