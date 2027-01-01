<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passkeys\Tenancy;

use Hypervel\Auth\Authenticatable;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Casts\AsBinary;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Request;
use Hypervel\Passkeys\Actions\PruneOrphanedPasskeys;
use Hypervel\Passkeys\Actions\VerifyPasskey;
use Hypervel\Passkeys\Contracts\PasskeyUser;
use Hypervel\Passkeys\Integrations\Tenancy\TenantPasskeyPurger;
use Hypervel\Passkeys\Passkey;
use Hypervel\Passkeys\PasskeyAuthenticatable;
use Hypervel\Passkeys\Passkeys;
use Hypervel\Passkeys\PasskeysServiceProvider;
use Hypervel\Passkeys\Support\WebAuthn;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\HasTenantAccess;
use Hypervel\Tenancy\Contracts\Tenant as TenantContract;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\DomainCanonicalBehavior;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\Models\TenantDomain;
use Hypervel\Tenancy\Models\TenantPurgeRecord;
use Hypervel\Tenancy\Resolution\DomainRecord;
use Hypervel\Tenancy\Resolution\DomainRoleRegistry;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\DefineEnvironment;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Passkeys\Fixtures\WebAuthnFixtures;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use RuntimeException;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\PublicKeyCredentialRequestOptions;

use function array_any;
use function in_array;
use function json_decode;
use function json_encode;
use function random_bytes;

#[WithConfig('database.default', 'testing')]
class PasskeysTenancyIntegrationTest extends TestCase
{
    use RefreshDatabase;
    use VerifiesDoubles;
    use WebAuthnFixtures;

    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            PasskeysServiceProvider::class,
        ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $config = $app->make('config');
        $providers = $config->array('auth.providers');
        $providers['passkey-global-users'] = [
            'driver' => 'eloquent',
            'model' => PasskeyGlobalMemberUser::class,
        ];
        $providers['passkey-tenant-users'] = [
            'driver' => 'eloquent',
            'model' => PasskeyTenantScopedUser::class,
        ];

        $config->set([
            'app.url' => 'https://central.example.test',
            'app.force_https' => true,
            'auth.guards.web.provider' => 'passkey-global-users',
            'auth.providers' => $providers,
            'passkeys.relying_party_id' => null,
            'passkeys.allowed_origins' => null,
            'passkeys.user_handle_secret' => 'test-passkey-secret',
            'tenancy.surfaces.central' => ['central.example.test'],
            'tenancy.surfaces.landlord' => ['admin.landlord.test'],
            'tenancy.roles.app.port' => 8443,
            'tenancy.roles.path-app' => [
                'guard' => 'web',
                'requires_tenant' => true,
                'session' => 'isolated',
                'resolver' => 'path',
                'port' => null,
                'on_unresolved' => 'abort',
                'canonical_default' => 'serve',
            ],
        ]);
    }

    protected function setUpInCoroutine(): void
    {
        $migration = require __DIR__ . '/../../../src/passkeys/database/migrations/2024_01_01_000000_create_passkeys_table.php';
        $migration->up();

        Schema::create('passkey_global_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email');
            $table->json('tenant_ids')->nullable();
        });

        Schema::create('passkey_tenant_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantUuid();
            $table->string('name');
            $table->string('email');
            $table->softDeletes();
        });
    }

    public function testRegistersGlobalPasskeysTableAndPurgeCleaner(): void
    {
        $this->assertTrue(
            $this->app->make(TenantTablePolicyRegistrar::class)->declaresGlobal('passkeys'),
        );

        $cleaners = [...$this->app->tagged(TenantExternalStateCleaner::TAG)];
        $this->assertTrue(array_any(
            $cleaners,
            static fn (object $cleaner): bool => $cleaner instanceof TenantPasskeyPurger,
        ));
    }

    public function testFourTierRelyingPartyIdAndAllowedOriginsResolution(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenancy = $this->app->make(TenancyManager::class);
        $roles = $this->app->make(DomainRoleRegistry::class);

        RequestContext::set(Request::create('https://alpha.example.test:8443/passkeys/login'));

        // Tier 4: central / no resolution falls back to app.url.
        $this->assertSame('central.example.test', Passkeys::relyingPartyId());
        $this->assertSame(['https://central.example.test'], Passkeys::allowedOrigins());

        // Tier 3: domain-resolved tenant uses its proved serving hostname and role origin (with port).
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
        $this->assertSame('alpha.example.test', Passkeys::relyingPartyId());
        $this->assertSame(['https://alpha.example.test:8443'], Passkeys::allowedOrigins());

        // Tier 3: landlord surface resolution uses configured landlord hostname and origin.
        $tenancy->establish(new ResolutionOutcome(
            tenant: $tenancy->landlord(),
            resolver: 'surface',
            role: $roles->get('landlord'),
        ));
        $this->assertSame('admin.landlord.test', Passkeys::relyingPartyId());
        $this->assertSame(['https://admin.landlord.test'], Passkeys::allowedOrigins());

        // Tier 3 returns null for path-resolved tenant (no proved serving domain) -> Tier 4 app.url fallback.
        $tenancy->establish(new ResolutionOutcome(
            tenant: $tenantA,
            resolver: 'path',
            role: $roles->get('path-app'),
        ));
        $this->assertSame('central.example.test', Passkeys::relyingPartyId());
        $this->assertSame(['https://central.example.test'], Passkeys::allowedOrigins());

        // Tier 2: explicit config overrides Tenancy (and explicit '' / [] fails closed without falling back).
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
        config([
            'passkeys.relying_party_id' => 'shared.example.test',
            'passkeys.allowed_origins' => ['https://shared.example.test'],
        ]);
        $this->assertSame('shared.example.test', Passkeys::relyingPartyId());
        $this->assertSame(['https://shared.example.test'], Passkeys::allowedOrigins());
        $this->assertFalse(Passkeys::hasDynamicAllowedOrigins());

        config([
            'passkeys.relying_party_id' => '',
            'passkeys.allowed_origins' => [],
        ]);
        $this->assertThrows(fn () => Passkeys::relyingPartyId(), RuntimeException::class, 'Passkey relying party ID must not be empty.');
        $this->assertThrows(fn () => Passkeys::allowedOrigins(), RuntimeException::class, 'At least one passkey allowed origin must be configured.');

        // Tier 1: explicit app resolver overrides everything and fails closed on empty result.
        Passkeys::resolveRelyingPartyIdUsing(static fn (): string => 'callback.example.test');
        Passkeys::allowedOriginsUsing(static fn (): array => ['https://callback.example.test']);
        $this->assertSame('callback.example.test', Passkeys::relyingPartyId());
        $this->assertSame(['https://callback.example.test'], Passkeys::allowedOrigins());

        Passkeys::resolveRelyingPartyIdUsing(static fn (): string => '');
        Passkeys::allowedOriginsUsing(static fn (): array => []);
        $this->assertThrows(fn () => Passkeys::relyingPartyId(), RuntimeException::class);
        $this->assertThrows(fn () => Passkeys::allowedOrigins(), RuntimeException::class);
    }

    public function testWebAuthnCeremonyManagersStayDynamicAcrossTwoTenantHostsOnOneWorker(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);
        $tenancy = $this->app->make(TenancyManager::class);
        $roles = $this->app->make(DomainRoleRegistry::class);
        $source = $this->createCredentialSource('tenant-user-handle');
        $calls = 0;

        WebAuthn::configureCeremonyStepManagerFactoryUsing(
            static function (CeremonyStepManagerFactory $factory) use (&$calls): CeremonyStepManagerFactory {
                ++$calls;

                return $factory;
            },
        );

        foreach ([
            [$tenantA, 'alpha.example.test', 1],
            [$tenantB, 'beta.example.test', 2],
        ] as [$tenant, $host, $signCount]) {
            RequestContext::set(Request::create("https://{$host}:8443/passkeys/login"));
            $tenancy->establish(new ResolutionOutcome(
                tenant: $tenant,
                resolver: 'domain',
                role: $roles->get('app'),
                domain: new DomainRecord(
                    tenantKey: $tenant->id,
                    hostname: $host,
                    role: 'app',
                    isPrimary: true,
                    canonicalBehavior: DomainCanonicalBehavior::Serve,
                ),
            ));

            $this->assertTrue(Passkeys::hasDynamicAllowedOrigins());

            WebAuthn::assertionValidator()->check(
                credentialRecord: $source,
                authenticatorAssertionResponse: $this->createSignedAssertionResponse(
                    challenge: $challenge = random_bytes(32),
                    origin: "https://{$host}:8443",
                    signCount: $signCount,
                    rpId: $host,
                ),
                publicKeyCredentialRequestOptions: PublicKeyCredentialRequestOptions::create(
                    challenge: $challenge,
                    rpId: $host,
                ),
                host: $host,
                userHandle: $source->userHandle,
            );
        }

        $this->assertSame(2, $calls);
    }

    public function testPasskeyLoginAndStandaloneManagementRoutesEnforceTenantMembership(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);
        $tenancy = $this->app->make(TenancyManager::class);

        foreach ([[$tenantA, 'alpha.example.test'], [$tenantB, 'beta.example.test']] as [$tenant, $host]) {
            $tenancy->forTenant($tenant, static fn () => TenantDomain::factory()
                ->type('app')->primary()->verified()->validated()->activated()
                ->create(['domain' => $host]));
        }

        $user = PasskeyGlobalMemberUser::create([
            'name' => 'Member',
            'email' => 'member@example.test',
            'tenant_ids' => [$tenantA->id],
        ]);
        $passkey = $this->createPasskey($user, 'Y3JlZC1tZW1iZXI');
        $request = Request::create('https://alpha.example.test/passkeys/login');

        // Central login works; active tenant enforces membership even when app callback permits.
        Passkeys::authorizeLoginUsing(static fn (): bool => true);
        $this->assertTrue(Passkeys::allowsLogin($request, $passkey));
        $this->assertTrue($tenancy->forTenant($tenantA, static fn (): bool => Passkeys::allowsLogin($request, $passkey)));
        $this->assertFalse($tenancy->forTenant($tenantB, static fn (): bool => Passkeys::allowsLogin($request, $passkey)));

        // Standalone routes attach domain resolution + session on the group and access:optional on auth routes.
        $loginMiddleware = Route::getRoutes()->getByName('passkey.login')->middleware();
        $manageMiddleware = Route::getRoutes()->getByName('passkey.registration-options')->middleware();
        $this->assertContains('tenancy.resolve-domain:optional', $loginMiddleware);
        $this->assertContains('tenancy.session', $loginMiddleware);
        $this->assertNotContains('tenancy.access:optional', $loginMiddleware);
        $this->assertContains('tenancy.access:optional', $manageMiddleware);

        // In shared platform cookie mode, a member of A is denied on B's authenticated passkey routes.
        config(['tenancy.session.mode' => 'shared']);
        $this->actingAs($user, 'web')
            ->getJson('https://beta.example.test/passkeys/confirm/options')
            ->assertStatus(config()->integer('tenancy.access_denial_status'));

        $this->actingAs($user, 'web')
            ->getJson('https://alpha.example.test/passkeys/confirm/options')
            ->assertOk();
    }

    #[DefineEnvironment('withCustomPasskeysGuard')]
    public function testCustomPasskeysGuardBindsItsOwnTenantSession(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->forTenant($tenantA, static fn () => TenantDomain::factory()
            ->type('app')->primary()->verified()->validated()->activated()
            ->create(['domain' => 'alpha.example.test']));

        $user = PasskeyGlobalMemberUser::create([
            'name' => 'Member',
            'email' => 'member@example.test',
            'tenant_ids' => [$tenantA->id],
        ]);
        $passkey = $this->createPasskey($user, 'Y3JlZC1jdXN0b20tZ3VhcmQ');

        $verify = Double::for(VerifyPasskey::class)->strict();
        $verify->expects('__invoke')->returns($passkey);
        $this->instance(VerifyPasskey::class, $verify);

        $this->withSession(['passkey.verification_options_members' => WebAuthn::toJson($this->createRequestOptions())])
            ->postJson('https://alpha.example.test/passkeys/login', ['credential' => $this->createAssertionCredential()])
            ->assertOk()
            ->assertSessionHas('_tenancy.binding.v1.members', $tenantA->id)
            ->assertSessionMissing('_tenancy.binding.v1.web');
    }

    protected function withCustomPasskeysGuard(Application $app): void
    {
        $app->make('config')->set([
            'auth.guards.members' => ['driver' => 'session', 'provider' => 'passkey-global-users'],
            'passkeys.guard' => 'members',
        ]);
    }

    public function testPurgerDeletesOnlyTargetTenantsScopedPasskeysAcrossBoundedDeliveriesAndSkipsQueriesForSharedUsers(): void
    {
        $tenantA = Tenant::factory()->create([
            'slug' => 'alpha',
            'status' => TenantStatus::Provisioning,
        ]);
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);
        $tenancy = $this->app->make(TenancyManager::class);

        Relation::morphMap(['tenant-passkey-user' => PasskeyTenantScopedUser::class], false);

        try {
            $globalUser = PasskeyGlobalMemberUser::create([
                'name' => 'Global',
                'email' => 'global@example.test',
                'tenant_ids' => [$tenantA->id],
            ]);
            $globalPasskey = $this->createPasskey($globalUser, 'cred-global');

            $ownerWithoutPasskeys = $tenancy->forTenant($tenantA, static function (): PasskeyTenantScopedUser {
                $user = new PasskeyTenantScopedUser([
                    'name' => 'A Empty',
                    'email' => 'empty@example.test',
                ]);
                $user->id = '00000000-0000-7000-8000-000000000001';
                $user->save();

                return $user;
            });
            $userA = $tenancy->forTenant($tenantA, static function (): PasskeyTenantScopedUser {
                $user = new PasskeyTenantScopedUser([
                    'name' => 'A Active',
                    'email' => 'a@example.test',
                ]);
                $user->id = '00000000-0000-7000-8000-000000000002';
                $user->save();

                return $user;
            });
            $softDeletedA = $tenancy->forTenant($tenantA, static function (): PasskeyTenantScopedUser {
                $user = new PasskeyTenantScopedUser([
                    'name' => 'A Trashed',
                    'email' => 'trashed@example.test',
                ]);
                $user->id = '00000000-0000-7000-8000-000000000003';
                $user->save();
                $user->delete();

                return $user;
            });
            $userB = $tenancy->forTenant($tenantB, static fn (): PasskeyTenantScopedUser => PasskeyTenantScopedUser::create([
                'name' => 'B Active',
                'email' => 'b@example.test',
            ]));

            $passkeyA = $this->createPasskey($userA, 'cred-a');
            $passkeyTrashedA = $this->createPasskey($softDeletedA, 'cred-a-trashed');
            $passkeyB = $this->createPasskey($userB, 'cred-b');

            // Shared-user-only provider config runs zero DB queries.
            config([
                'auth.providers' => [
                    'users' => ['driver' => 'eloquent', 'model' => PasskeyGlobalMemberUser::class],
                ],
            ]);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $sharedResult = $this->app->make(TenantPasskeyPurger::class)->clean($tenantA);
            $sharedQueries = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertTrue($sharedResult->completed);
            $this->assertSame([], $sharedQueries);

            // TenantPurger resumes TenantPasskeyPurger across bounded deliveries using durable cursor progress.
            config([
                'auth.providers' => [
                    'global' => ['driver' => 'eloquent', 'model' => PasskeyGlobalMemberUser::class],
                    'tenant' => ['driver' => 'eloquent', 'model' => PasskeyTenantScopedUser::class],
                ],
                'queue.connections.tenancy-test' => [
                    'driver' => 'redis',
                    'retry_after' => 3900,
                ],
                'tenancy.data_operations.connection' => 'tenancy-test',
                'tenancy.data_operations.queue' => 'tenancy-data',
                'tenancy.data_operations.chunk_size' => 1,
                'tenancy.data_operations.chunks_per_delivery' => 1,
                'tenancy.schema.global_tables' => ['passkey_global_users'],
            ]);

            $externalState = Double::for(TenantExternalStatePurger::class)->strict();
            $externalState->expects('deleteFiles');
            $externalState->expects('deleteExternalState');
            $this->instance(TenantExternalStatePurger::class, $externalState->instance());

            $purger = $this->app->make(TenantPurger::class);
            $operationUuid = (string) Str::uuid7();

            $pass1 = $purger->purge($tenantA->getTenantKey(), $operationUuid, initial: true);
            $this->assertFalse($pass1->initialStageCompleted);
            $this->assertSame(
                [TenantPasskeyPurger::class => [PasskeyTenantScopedUser::class => $ownerWithoutPasskeys->getKey()]],
                TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
            );
            $this->assertDatabaseHas('passkeys', ['id' => $passkeyA->getKey()]);
            $this->assertDatabaseHas('passkeys', ['id' => $passkeyTrashedA->getKey()]);

            $pass2 = $purger->purge($tenantA->getTenantKey(), $operationUuid, initial: true);
            $this->assertFalse($pass2->initialStageCompleted);
            $this->assertSame(
                [TenantPasskeyPurger::class => [PasskeyTenantScopedUser::class => $userA->getKey()]],
                TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
            );
            $this->assertDatabaseMissing('passkeys', ['id' => $passkeyA->getKey()]);
            $this->assertDatabaseHas('passkeys', ['id' => $passkeyTrashedA->getKey()]);

            $pass3 = $purger->purge($tenantA->getTenantKey(), $operationUuid, initial: true);
            $this->assertFalse($pass3->initialStageCompleted);
            $this->assertSame(
                [TenantPasskeyPurger::class => [PasskeyTenantScopedUser::class => $softDeletedA->getKey()]],
                TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
            );
            $this->assertDatabaseMissing('passkeys', ['id' => $passkeyTrashedA->getKey()]);

            $result = $purger->purge($tenantA->getTenantKey(), $operationUuid, initial: true);
            $this->assertTrue($result->initialStageCompleted);
            $this->assertSame(
                [TenantPasskeyPurger::class => true],
                TenantPurgeRecord::query()->findOrFail($operationUuid)->cleaner_progress,
            );

            for ($delivery = 0; ! $result->completed && $delivery < 10; ++$delivery) {
                $result = $purger->purge($tenantA->getTenantKey(), $operationUuid);
            }

            $this->assertTrue($result->completed);
            $this->assertNull(Tenant::query()->find($tenantA->getTenantKey()));
            $this->assertDatabaseMissing('passkeys', ['id' => $passkeyA->getKey()]);
            $this->assertDatabaseMissing('passkeys', ['id' => $passkeyTrashedA->getKey()]);
            $this->assertDatabaseHas('passkeys', ['id' => $passkeyB->getKey()]);
            $this->assertDatabaseHas('passkeys', ['id' => $globalPasskey->getKey()]);
        } finally {
            Relation::morphMap([], false);
        }
    }

    public function testPurgerPhysicallyDeletesPasskeysWhenCustomPasskeyModelUsesSoftDeletes(): void
    {
        Schema::table('passkeys', static function (Blueprint $table): void {
            $table->softDeletes();
        });
        Passkeys::usePasskeyModel(SoftDeletingPasskey::class);

        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);
        $tenancy = $this->app->make(TenancyManager::class);

        $userA = $tenancy->forTenant($tenantA, static fn (): PasskeyTenantScopedUser => PasskeyTenantScopedUser::create([
            'name' => 'A',
            'email' => 'a@example.test',
        ]));
        $userB = $tenancy->forTenant($tenantB, static fn (): PasskeyTenantScopedUser => PasskeyTenantScopedUser::create([
            'name' => 'B',
            'email' => 'b@example.test',
        ]));

        $activePasskeyA = $this->createPasskey($userA, 'cred-soft-a-active');
        $trashedPasskeyA = $this->createPasskey($userA, 'cred-soft-a-trashed');
        $trashedPasskeyA->delete();
        $passkeyB = $this->createPasskey($userB, 'cred-soft-b');

        config([
            'auth.providers' => [
                'tenant' => ['driver' => 'eloquent', 'model' => PasskeyTenantScopedUser::class],
            ],
        ]);

        $result = $this->app->make(TenantPasskeyPurger::class)->clean($tenantA);

        $this->assertTrue($result->completed);
        $this->assertDatabaseMissing('passkeys', ['id' => $activePasskeyA->getKey()]);
        $this->assertDatabaseMissing('passkeys', ['id' => $trashedPasskeyA->getKey()]);
        $this->assertDatabaseHas('passkeys', ['id' => $passkeyB->getKey(), 'deleted_at' => null]);
    }

    public function testBinaryOwnerKeysSurvivePruningAndResumeTenantCleanupAsText(): void
    {
        Schema::create('passkey_binary_users', static function (Blueprint $table): void {
            $table->binary('id', length: 16, fixed: true)->primary();
            $table->tenantUuid();
            $table->string('name');
            $table->string('email');
            $table->softDeletes();
        });
        config([
            'auth.providers' => ['tenant' => ['driver' => 'custom', 'model' => BinaryPasskeyOwner::class]],
            'tenancy.data_operations.chunk_size' => 1,
            'tenancy.data_operations.chunks_per_delivery' => 1,
        ]);

        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);
        $tenancy = $this->app->make(TenancyManager::class);
        $register = function (string $name): BinaryPasskeyOwner {
            $owner = BinaryPasskeyOwner::create(['name' => $name, 'email' => "{$name}@example.test"]);
            $this->createPasskey($owner, $name);

            return $owner;
        };
        $tenancy->forTenant($tenantA, static fn () => [$register('first'), $register('second')]);
        $otherOwner = $tenancy->forTenant($tenantB, static fn () => $register('other'));

        $this->assertSame([], $this->app->make(PruneOrphanedPasskeys::class)());

        $purger = $this->app->make(TenantPasskeyPurger::class);
        $cursor = [];
        foreach ([2, 1] as $remaining) {
            $result = $purger->clean($tenantA, $cursor);
            $this->assertFalse($result->completed);
            $this->assertDatabaseCount('passkeys', $remaining);
            $cursor = json_decode(json_encode($result->cursor, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        }
        $this->assertTrue($purger->clean($tenantA, $cursor)->completed);
        $this->assertDatabaseHas('passkeys', ['user_id' => $otherOwner->getKey()]);

        $tenancy->forTenant($tenantB, $otherOwner->forceDelete(...));
        $this->assertDatabaseCount('passkeys', 0);
    }

    public function testCentralOrphanPrunerRejectsActiveTenantAndPreservesLiveOwnersAcrossTenants(): void
    {
        $tenantA = Tenant::factory()->create(['slug' => 'alpha']);
        $tenantB = Tenant::factory()->create(['slug' => 'beta']);
        $tenancy = $this->app->make(TenancyManager::class);

        $userA = $tenancy->forTenant($tenantA, static fn (): PasskeyTenantScopedUser => PasskeyTenantScopedUser::create([
            'name' => 'A',
            'email' => 'a@example.test',
        ]));
        $userB = $tenancy->forTenant($tenantB, static fn (): PasskeyTenantScopedUser => PasskeyTenantScopedUser::create([
            'name' => 'B',
            'email' => 'b@example.test',
        ]));
        $orphanUser = $tenancy->forTenant($tenantA, static fn (): PasskeyTenantScopedUser => PasskeyTenantScopedUser::create([
            'name' => 'Orphan',
            'email' => 'orphan@example.test',
        ]));

        $passkeyA = $this->createPasskey($userA, 'cred-live-a');
        $passkeyB = $this->createPasskey($userB, 'cred-live-b');
        $orphanPasskey = $this->createPasskey($orphanUser, 'cred-orphan');
        $tenancy->forTenant($tenantA, static fn () => PasskeyTenantScopedUser::query()->whereKey($orphanUser->id)->forceDelete());

        $pruner = $this->app->make(PruneOrphanedPasskeys::class);

        // Fails closed while a tenant is active.
        try {
            $tenancy->forTenant($tenantA, static fn () => $pruner());
            $this->fail('Expected tenant-scoped prune invocation to fail.');
        } catch (TenancyException) {
            // Expected.
        }

        // Central prune counts and deletes only the orphan while keeping both tenants' live credentials.
        $this->assertSame([PasskeyTenantScopedUser::class => 1], $pruner(dryRun: true));
        $this->assertSame([PasskeyTenantScopedUser::class => 1], $pruner());
        $this->assertFalse($tenancy->isBypassed());

        $this->assertDatabaseHas('passkeys', ['id' => $passkeyA->getKey()]);
        $this->assertDatabaseHas('passkeys', ['id' => $passkeyB->getKey()]);
        $this->assertDatabaseMissing('passkeys', ['id' => $orphanPasskey->getKey()]);
    }

    private function createPasskey(Model&PasskeyUser $user, string $credentialId): Passkey
    {
        /** @var Passkey $passkey */
        return $user->passkeys()->create([
            'name' => 'Device',
            'credential_id' => $credentialId,
            'credential' => ['id' => $credentialId],
        ]);
    }
}

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property array<int, string> $tenant_ids
 */
class PasskeyGlobalMemberUser extends Model implements AuthenticatableContract, HasTenantAccess, PasskeyUser
{
    use Authenticatable;
    use PasskeyAuthenticatable;
    use HasUuids;

    protected ?string $table = 'passkey_global_users';

    protected array $fillable = ['name', 'email', 'tenant_ids'];

    protected array $casts = ['tenant_ids' => 'array'];

    public bool $timestamps = false;

    /**
     * Authenticate these users without a password.
     */
    public function getAuthPassword(): ?string
    {
        return null;
    }

    /**
     * Disable remember tokens for this table.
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

/**
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $email
 */
class PasskeyTenantScopedUser extends Model implements AuthenticatableContract, HasTenantAccess, PasskeyUser
{
    use Authenticatable;
    use PasskeyAuthenticatable;
    use HasUuids;
    use SoftDeletes;
    use TenantScoped;

    protected ?string $table = 'passkey_tenant_users';

    protected array $fillable = ['name', 'email'];

    public bool $timestamps = false;

    /**
     * Authenticate these users without a password.
     */
    public function getAuthPassword(): ?string
    {
        return null;
    }

    /**
     * Disable remember tokens for this table.
     */
    public function getRememberTokenName(): string
    {
        return '';
    }
}

final class BinaryPasskeyOwner extends PasskeyTenantScopedUser
{
    protected ?string $table = 'passkey_binary_users';

    protected function casts(): array
    {
        return ['id' => AsBinary::uuid()];
    }
}

class SoftDeletingPasskey extends Passkey
{
    use SoftDeletes;

    protected ?string $table = 'passkeys';
}
