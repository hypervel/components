<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Passport\KeyGenerator;
use Hypervel\Passport\Passport;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\CreateTenant;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Events\PassportKeyRotationDue;
use Hypervel\Tenancy\Jobs\ProvisionPassportKeys;
use Hypervel\Tenancy\Jobs\RotatePassportKeys;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Tests\Tenancy\Fixtures\Passport\PushedAuthorizationRequest;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SigningKey;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_fill;
use function Hypervel\Testbench\default_migration_path;
use function str_repeat;

class PassportKeyQueueTest extends PassportTestCase
{
    use VerifiesDoubles;

    /**
     * Load only the queue tables alongside the UUID application schema.
     */
    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom([
            default_migration_path() . '/0001_01_01_000006_testbench_create_jobs_table.php',
            default_migration_path() . '/0001_01_01_000007_testbench_create_failed_jobs_table.php',
        ]);
    }

    /**
     * Configure real database queue deliveries for per-tenant key management.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set([
            'tenancy.passport.servers' => 'tenant',
            'passport.key_store' => 'database',
            'cache.default' => 'file',
            'queue.default' => 'database',
        ]);
        Passport::useSigningKeyModel(SigningKey::class);
        Passport::usePushedAuthorizationRequestModel(PushedAuthorizationRequest::class);
    }

    /**
     * Keep integration fixtures fast while preserving real key storage and queue behavior.
     */
    protected function setUpInCoroutine(): void
    {
        parent::setUpInCoroutine();
        $generator = Double::for(KeyGenerator::class)->strict();
        $generator->allows('generate')->resolves(
            static fn (int $length): array => (new KeyGenerator)->generate(2048),
        );
        $this->app->instance(KeyGenerator::class, $generator);
    }

    public function testProvisioningRunsInTheQueuedTenantsContextAndIsIdempotent(): void
    {
        $caller = $this->tenant('caller');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($caller);
        $target = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Target', 'slug' => 'target',
        ], TenantStatus::Provisioning);

        $this->assertSame($caller->id, $tenancy->tenantKey());
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('oauth_signing_keys')->count());
        $this->workQueue();
        $this->assertSame($caller->id, $tenancy->tenantKey());
        $this->assertSame([$target->getTenantKey()], DB::table('oauth_signing_keys')->pluck('tenant_id')->all());
        $tenancy->forTenant($target, static function (): void {
            ProvisionPassportKeys::dispatch();
        });
        $this->workQueue();

        $this->assertSame(1, DB::table('oauth_signing_keys')->count());
        $this->assertSame(TenantStatus::Provisioning, $target->fresh()->status);
        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    public function testCentralRotationQueuesAutomaticTenantsAndNotifiesManualTenantsInContext(): void
    {
        $automatic = $this->tenant('automatic');
        $manual = $this->tenant('manual');
        $tenancy = $this->app->make(TenancyManager::class);
        $keys = $this->app->make(SigningKeyRepository::class);
        $this->app->make(TenantSettings::class)->set($manual, 'passport.key_rotation_mode', 'manual');
        $manual = $manual->fresh();

        foreach ([$automatic, $manual] as $tenant) {
            $tenancy->forTenant($tenant, fn () => $keys->create(2048));
        }

        $this->travelTo(CarbonImmutable::now()->addDays(config()->integer('passport.key_rotation.days') + 1));
        $notifications = [];
        Event::listen(PassportKeyRotationDue::class, function (PassportKeyRotationDue $event) use ($tenancy, &$notifications): void {
            $notifications[] = [$event->tenantKey, $tenancy->tenantKey(), $event->signingKeyId];
        });
        $keys->rotateDueKeys();
        $keys->rotateDueKeys();

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(2, DB::table('oauth_signing_keys')->count());
        $this->assertCount(2, $notifications);
        $this->assertSame($manual->id, $notifications[0][0]);
        $this->assertSame($manual->id, $notifications[0][1]);
        $this->assertNull($tenancy->tenantKey());
        $tenancy->setTenant($manual);
        $this->workQueue();

        $this->assertSame($manual->id, $tenancy->tenantKey());
        $this->assertSame(2, DB::table('oauth_signing_keys')->where('tenant_id', $automatic->id)->count());
        $this->assertSame(1, SigningKey::count());
        $tenancy->forgetTenant();
        $keys->rotateDueKeys();
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function testQueuedRotationRechecksAChangeToManualMode(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $keys = $this->app->make(SigningKeyRepository::class);
        $tenancy->forTenant($tenant, fn () => $keys->create(2048));
        $this->travelTo(CarbonImmutable::now()->addDays(config()->integer('passport.key_rotation.days') + 1));
        $keys->rotateDueKeys();
        $this->app->make(TenantSettings::class)->set($tenant, 'passport.key_rotation_mode', 'manual');
        $notified = false;
        Event::listen(PassportKeyRotationDue::class, function () use (&$notified): void {
            $notified = true;
        });
        $this->workQueue();

        $this->assertTrue($notified);
        $this->assertSame(1, DB::table('oauth_signing_keys')->count());
        $this->assertNull($tenancy->tenantKey());
    }

    public function testCentralScanPagesDueOwnersSkipsUnavailableTenantsAndPrunesWithoutDispatch(): void
    {
        Queue::fake();
        $tenants = [];
        $keys = [];
        $expected = [];
        $now = CarbonImmutable::now();
        $dueAt = $now->subDays(config()->integer('passport.key_rotation.days') + 1);

        $owners = [
            ...array_fill(0, 1000, [TenantStatus::Active, null, true]),
            [TenantStatus::Active, str_repeat('a', 32), true],
            [TenantStatus::Provisioning, null, true],
            [TenantStatus::Suspended, null, false],
            [TenantStatus::Archived, null, false],
            [TenantStatus::Provisioning, str_repeat('a', 32), false],
        ];

        foreach ($owners as $index => [$status, $manifestHash, $eligible]) {
            $owner = (string) Str::uuid7();
            $tenants[] = [
                'id' => $owner, 'name' => 'Tenant', 'slug' => 'tenant-' . $index,
                'status' => $status->value, 'settings' => '{}',
                'imported_manifest_hash' => $manifestHash,
            ];
            $keys[] = [
                'id' => (string) Str::uuid7(), 'tenant_id' => $owner,
                'public_key' => 'unused', 'private_key' => 'unused', 'activates_at' => $dueAt,
            ];
            if ($eligible) {
                $expected[] = $owner;
            }
        }

        DB::table('tenants')->insert($tenants);
        DB::table('oauth_signing_keys')->insert($keys);
        $pruneOwner = $this->tenant('prune-only');
        $retired = (string) Str::uuid7();
        $current = (string) Str::uuid7();
        DB::table('oauth_signing_keys')->insert([
            ['id' => $retired, 'tenant_id' => $pruneOwner->id, 'public_key' => 'unused', 'private_key' => 'unused',
                'activates_at' => $dueAt, 'retires_at' => $now->subSecond()],
            ['id' => $current, 'tenant_id' => $pruneOwner->id, 'public_key' => 'unused', 'private_key' => 'unused',
                'activates_at' => $now->subSecond(), 'retires_at' => null],
        ]);

        $this->app->make(SigningKeyRepository::class)->rotateDueKeys();

        $dispatched = Queue::pushed(RotatePassportKeys::class)->pluck('tenantKey')->all();
        $this->assertEqualsCanonicalizing($expected, $dispatched);
        $this->assertDatabaseMissing('oauth_signing_keys', ['id' => $retired]);
        $this->assertDatabaseHas('oauth_signing_keys', ['id' => $current]);
        $this->assertNull($this->app->make(TenancyManager::class)->tenantKey());
    }

    public function testCentralPruningRetiresOldKeysWithoutReplacingTheCurrentKey(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $keys = $this->app->make(SigningKeyRepository::class);
        [$old, $current] = $tenancy->forTenant($tenant, fn (): array => [
            $keys->create(2048), $keys->rotate(2048),
        ]);
        $this->travelTo($current->activates_at->addSecond());
        $this->assertSame(2, DB::table('oauth_signing_keys')->count());
        $keys->rotateDueKeys();

        $this->assertSame([$current->id], DB::table('oauth_signing_keys')->pluck('id')->all());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNull($tenancy->tenantKey());
    }

    #[DataProvider('unavailableTenants')]
    public function testProvisioningRejectsUnavailableTenantsAndRestoresTheCaller(string $state): void
    {
        $caller = $this->tenant('caller');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($caller);
        $target = $this->app->make(CreateTenant::class)->handle([
            'name' => 'Target', 'slug' => 'target',
        ], TenantStatus::Provisioning);

        if ($state === 'missing') {
            DB::table('tenants')->where('id', $target->id)->delete();
        } else {
            $target->withLifecycleMutation(function () use ($target, $state): void {
                $target->forceFill($state === 'archived'
                    ? ['status' => TenantStatus::Archived, 'archived_at' => now(), 'purge_eligible_at' => now()]
                    : ['imported_manifest_hash' => str_repeat('a', 32)])->save();
            });
        }

        $this->artisan('queue:work', [
            'connection' => 'database', '--once' => true, '--tries' => 1, '--memory' => 1024,
        ])->assertExitCode(0);
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(0, DB::table('oauth_signing_keys')->count());
        $this->assertSame($caller->id, $tenancy->tenantKey());
    }

    /**
     * Cover removed tenants and the two write-frozen lifecycle states.
     */
    public static function unavailableTenants(): array
    {
        return [['missing'], ['archived'], ['unfinished import']];
    }

    public function testLandlordProvisioningAndManualDueCommandUseTheLandlordContext(): void
    {
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->forTenant(Tenant::LANDLORD_KEY, static function (): void {
            ProvisionPassportKeys::dispatch();
        });
        $this->workQueue();
        $settings = $this->app->make(TenantSettings::class);
        $settings->set(Tenant::LANDLORD_KEY, 'passport.key_rotation_mode', 'manual');
        $this->travel(config()->integer('passport.key_rotation.days') + 1)->days();
        $notifications = [];
        Event::listen(PassportKeyRotationDue::class, function (PassportKeyRotationDue $event) use ($tenancy, &$notifications): void {
            $notifications[] = [$event->tenantKey, $tenancy->tenantKey()];
        });
        $this->app->make(SigningKeyRepository::class)->rotateDueKeys();
        $this->artisan('tenants:run', [
            'artisan_command' => ['passport:keys:rotate', '--due'], '--tenant' => 'landlord',
        ])->assertExitCode(0);

        $this->assertSame([
            [Tenant::LANDLORD_KEY, Tenant::LANDLORD_KEY],
            [Tenant::LANDLORD_KEY, Tenant::LANDLORD_KEY],
        ], $notifications);
        $this->assertSame(1, DB::table('oauth_signing_keys')->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNull($tenancy->tenantKey());
    }

    /**
     * Process one real queued job and fail if the worker records a failed delivery.
     */
    protected function workQueue(): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database', '--once' => true, '--tries' => 1, '--memory' => 1024,
        ])->assertExitCode(0);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }
}
