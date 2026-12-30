<?php

declare(strict_types=1);

namespace Hypervel\Tests\Saloon\Tenancy;

use DateInterval;
use DateTimeInterface;
use Hypervel\Cache\Exceptions\UnsupportedModelCacheStoreException;
use Hypervel\Config\Repository;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelNotFoundException;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\DatabaseTruncation;
use Hypervel\Saloon\Cache\CacheKey;
use Hypervel\Saloon\Cache\Contracts\Cacheable;
use Hypervel\Saloon\Cache\Traits\HasCaching;
use Hypervel\Saloon\Contracts\Authenticator;
use Hypervel\Saloon\Contracts\OAuthAuthenticator;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Facades\Saloon;
use Hypervel\Saloon\Http\Auth\AccessTokenAuthenticator;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Connectors\NullConnector;
use Hypervel\Saloon\Http\Faking\MockClient;
use Hypervel\Saloon\Http\Faking\MockResponse;
use Hypervel\Saloon\Http\PendingRequest;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Integrations\Tenancy\Models\OAuthAccount;
use Hypervel\Saloon\OAuthAccounts;
use Hypervel\Saloon\SaloonServiceProvider;
use Hypervel\Saloon\Traits\HasOAuthAccounts;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Actions\SuspendTenant;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\Graph\TenantTableGraph;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Database\Seeders\LandlordSeeder;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantArchivedException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Tenancy\Fixtures\RunsTenantDataOperations;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use UnitEnum;

use function array_any;
use function array_column;
use function array_diff;
use function array_map;
use function array_values;
use function glob;
use function Hypervel\Coroutine\parallel;
use function is_file;
use function strtolower;
use function unlink;
use function usleep;

#[WithConfig('database.default', 'testing')]
class SaloonIntegrationTest extends TestCase
{
    use DatabaseTruncation;
    use RunsTenantDataOperations;
    use VerifiesDoubles;

    protected TenancyManager $tenancy;

    protected SaloonAccountOwner $owner;

    /**
     * Register the optional account service.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [...parent::getPackageProviders($app), SaloonServiceProvider::class];
    }

    /**
     * Configure shared credential storage and the global account owner.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set([
            'cache.default' => 'array',
            'cache.stores.saloon-accounts' => ['driver' => 'file', 'path' => $app->storagePath('framework/cache/saloon-accounts')],
            'saloon.cache.store' => 'array',
            'saloon.oauth_accounts.cache' => ['enabled' => true, 'store' => 'saloon-accounts'],
            'queue.connections.tenancy-test' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
            'filesystems.disks.tenancy-export' => ['driver' => 'local', 'root' => $app->storagePath('saloon-exports')],
            'tenancy.export.disk' => 'tenancy-export',
        ]);
    }

    /**
     * Install the generated conditional OAuth accounts migration without holding a transaction during renewal.
     */
    protected function setUpInCoroutine(): void
    {
        Schema::morphUsingUuids();

        $before = glob(database_path('migrations/*_create_oauth_accounts_table.php')) ?: [];
        $generatedPath = null;

        try {
            $this->assertSame(0, Artisan::call('make:oauth-accounts-table'));
            $after = glob(database_path('migrations/*_create_oauth_accounts_table.php')) ?: [];
            $created = array_values(array_diff($after, $before));
            $this->assertCount(1, $created);
            $generatedPath = $created[0];
            (require $generatedPath)->up();
        } finally {
            if ($generatedPath !== null && is_file($generatedPath)) {
                unlink($generatedPath);
            }
            Schema::defaultMorphKeyType('int');
        }

        Schema::create('saloon_account_owners', function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        config([
            'tenancy.schema.global_tables' => [...config()->array('tenancy.schema.global_tables'), 'saloon_account_owners'],
        ]);
        $this->tenancy = $this->app->make(TenancyManager::class);
        $this->owner = SaloonAccountOwner::create();
    }

    /**
     * Remove optional schema and cached credentials.
     */
    protected function tearDownInCoroutine(): void
    {
        Schema::dropIfExists('oauth_accounts');
        Schema::dropIfExists('saloon_account_owners');
        $this->app->make('files')->deleteDirectory($this->app->storagePath('framework/cache/saloon-accounts'));
        $this->app->make('files')->deleteDirectory($this->app->storagePath('saloon-exports'));
    }

    public function testRelationsScopeReadsAndFillOwnership(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $account = $this->account($first, 'first-token');
        $other = $this->account($second, 'second-token');

        $this->tenancy->forTenant($first, function () use ($account, $other, $first): void {
            $this->assertSame([$account->id], $this->owner->oauthAccounts()->pluck('id')->all());
            $this->assertNull(OAuthAccount::find($other->id));
            $this->assertSame(0, OAuthAccount::whereKey($other->id)->update(['provider_account_id' => 'wrong']));
            $this->assertSame($first->id, $account->tenant_id);
            $this->assertTrue($account->owner->is($this->owner));
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRetainedAuthenticatorRejectsOtherTenantsEvenWithBypass(bool $warm): void
    {
        $first = $this->tenant('first');
        $account = $this->account($first, 'first-token');
        $authenticator = $this->tenancy->forTenant($first, fn () => $account->authenticator(fn () => $this->fail('Unexpected renewal')));
        if ($warm) {
            $this->tenancy->forTenant($first, fn () => $this->assertSame('Bearer first-token', $this->authorization($authenticator)));
        }

        $this->tenancy->setTenant($this->tenant('second'));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('another partition');
        $this->tenancy->withoutTenantScope(fn () => $this->authorization($authenticator));
    }

    public function testWarmAuthenticatorRequiresTenantContext(): void
    {
        $tenant = $this->tenant('first');
        $account = $this->account($tenant, 'token');
        $authenticator = $this->tenancy->forTenant($tenant, function () use ($account) {
            $authenticator = $account->authenticator(fn () => $this->fail('Unexpected renewal'));
            $this->authorization($authenticator);
            return $authenticator;
        });
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('partition is not available');
        $this->authorization($authenticator);
    }

    public function testWarmAuthenticationAvoidsDatabaseReadsAndReconnectInvalidatesTheCache(): void
    {
        $tenant = $this->tenant('first');
        $account = $this->account($tenant, 'token');
        $this->tenancy->forTenant($tenant, function () use ($account): void {
            $authenticator = $account->authenticator(fn () => $this->fail('Unexpected renewal'));
            $this->assertSame('Bearer token', $this->authorization($authenticator));
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->assertSame('Bearer token', $this->authorization($authenticator));
            $this->assertSame([], DB::getQueryLog());
            DB::disableQueryLog();

            $account->refresh()->update(['access_token' => 'reconnected']);
            $this->assertSame('Bearer reconnected', $this->authorization($authenticator));
        });
    }

    public function testConcurrentTenantContextsAndAccountCachesStayIsolated(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $accounts = [$this->account($first, 'first-token'), $this->account($second, 'second-token')];
        $tasks = [];
        foreach ([$first, $second] as $index => $tenant) {
            $authenticator = $this->tenancy->forTenant($tenant, function () use ($accounts, $index) {
                $authenticator = $accounts[$index]->authenticator(fn () => $this->fail('Unexpected renewal'));
                $this->authorization($authenticator);
                return $authenticator;
            });
            $tasks[] = fn () => $this->tenancy->forTenant($tenant, function () use ($authenticator): string {
                usleep(5000);
                return $this->authorization($authenticator);
            });
        }
        ConnectionResolver::releaseIdleConnections();
        $this->assertSame(['Bearer first-token', 'Bearer second-token'], parallel($tasks));
        $this->assertNull($this->tenancy->tenantKey());
    }

    public function testLandlordOwnedAccountAuthenticatesInItsTenantContext(): void
    {
        $this->app->make(LandlordSeeder::class)->ensureLandlordExists();
        $tenant = $this->tenant('customer');
        $platform = $this->account($this->tenancy->landlord(), 'platform-token');
        $this->tenancy->setTenant($tenant);
        $this->tenancy->forTenant($this->tenancy->landlord(), function () use ($platform): void {
            $this->assertSame('Bearer platform-token', $this->authorization($platform->authenticator(fn () => $this->fail('Unexpected renewal'))));
        });
    }

    public function testRenewalRunsInTheAccountTenantAndCannotRestoreADeletedAccount(): void
    {
        $tenant = $this->tenant('first');
        $account = $this->account($tenant, 'expired', expired: true);
        $this->tenancy->setTenant($tenant);
        $authenticator = $account->authenticator(function (OAuthAuthenticator $token) use ($account): OAuthAuthenticator {
            $this->assertSame('refresh-expired', $token->getRefreshToken());
            $this->assertSame($account->tenant_id, $this->tenancy->tenantKey());
            $account->delete();
            return new AccessTokenAuthenticator('late-token', 'rotated', CarbonImmutable::now()->addHour());
        });
        try {
            $this->authorization($authenticator);
            $this->fail('A deleted account must not authenticate.');
        } catch (ModelNotFoundException) {
            $this->assertNull(OAuthAccount::find($account->id));
        }
    }

    public function testRenewalPersistsOnlyItsTenantAndRejectsArchivedWrites(): void
    {
        $this->app->instance(DataOperationLocks::class, new DataOperationLocks(
            new Repository(['tenancy' => ['data_operations' => [
                ...config('tenancy.data_operations'),
                'lock_store' => 'array',
            ]]]),
            $this->app->make(CacheFactory::class),
        ));
        $tenant = $this->tenant('first');
        $other = $this->tenant('second');
        $account = $this->account($tenant, 'expired', expired: true);
        $second = $this->account($other, 'second-token');
        $this->tenancy->setTenant($tenant);
        $tenant = $this->app->make(SuspendTenant::class)->handle($tenant);
        $authenticator = $account->authenticator(function () use ($other, $second): OAuthAuthenticator {
            $this->tenancy->forTenant($other, fn () => $this->assertSame('second-token', OAuthAccount::findOrFail($second->id)->access_token));
            return new AccessTokenAuthenticator('renewed', 'rotated', CarbonImmutable::now()->addHour());
        });
        $this->assertSame('Bearer renewed', $this->authorization($authenticator));
        $this->assertSame('rotated', $account->refresh()->refresh_token);
        $account->update(['expires_at' => CarbonImmutable::now()->subMinute()]);
        $this->app->make(ArchiveTenant::class)->handle($tenant);
        $this->expectException(TenantArchivedException::class);
        $this->authorization($authenticator);
    }

    public function testARefreshCallbackCannotApplyCredentialsAfterChangingTenantContext(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $account = $this->account($first, 'expired', expired: true);
        $other = $this->account($second, 'second-token');
        $this->tenancy->setTenant($first);
        $authenticator = $account->authenticator(function () use ($second): OAuthAuthenticator {
            $this->tenancy->setTenant($second);
            return new AccessTokenAuthenticator('wrong-context-token');
        });

        try {
            $this->authorization($authenticator);
            $this->fail('A changed tenant context must not authenticate.');
        } catch (LogicException $exception) {
            $this->assertSame('The OAuth account belongs to another partition.', $exception->getMessage());
        }
        $this->assertSame('second-token', $other->refresh()->access_token);
        $this->tenancy->forTenant($first, fn () => $this->assertSame('expired', $account->refresh()->access_token));
    }

    public function testExportOmitsProviderCredentialsAndTheAccountTableCanRemainUninstalled(): void
    {
        $this->app->make(LandlordSeeder::class)->ensureLandlordExists();
        $tenant = $this->tenant('first');
        $this->account($tenant, 'private-grant');
        $this->archiveTenant($tenant);
        $manifest = $this->exportTenant($tenant, TenantArchivePath::from('saloon-export'));
        $this->assertNotContains('oauth_accounts', array_column($manifest->tables, 'name'));

        Schema::drop('oauth_accounts');
        $tables = array_map(fn ($node) => $node->table, $this->app->make(TenantTableGraph::class)->tables());
        $this->assertNotContains('oauth_accounts', $tables);
    }

    public function testTenantCacheDriverIsRejectedByThePublicSharedStoreValidator(): void
    {
        config(['cache.stores.tenant-accounts' => ['driver' => 'tenant', 'store' => 'array'], 'saloon.oauth_accounts.cache.store' => 'tenant-accounts']);
        $tenant = $this->tenant('first');
        $this->expectException(UnsupportedModelCacheStoreException::class);
        $this->expectExceptionMessage('TenantCacheStore');
        $this->account($tenant, 'token');
    }

    public function testPurgeInvalidatesOnlyTheTargetAccount(): void
    {
        $first = $this->tenant('first', TenantStatus::Provisioning);
        $second = $this->tenant('second');
        $accounts = $this->app->make(OAuthAccounts::class);
        $identities = [];
        foreach ([$first, $second] as $tenant) {
            $account = $this->account($tenant, $tenant->slug);
            $identities[] = $this->tenancy->forTenant($tenant, function () use ($accounts, $account) {
                $identity = $accounts->identity($account);
                $accounts->find($identity);
                return $identity;
            });
        }
        $external = Double::for(TenantExternalStatePurger::class)->strict();
        $external->expects('deleteFiles');
        $external->expects('deleteExternalState');
        $this->app->instance(TenantExternalStatePurger::class, $external);
        $this->tenancy->setTenant($second);
        $result = $this->app->make(TenantPurger::class)->purge($first->id, (string) Str::uuid7(), initial: true);
        $this->assertTrue($result->completed);
        $this->assertSame($second->id, $this->tenancy->tenantKey());
        $this->assertSame('second', $accounts->find($identities[1])->access_token);
        $this->expectException(ModelNotFoundException::class);
        $this->tenancy->forTenant($first, fn () => $accounts->find($identities[0]));
    }

    public function testGeneratedMigrationUsesTenantColumnsAndCompositeIndexes(): void
    {
        $indexes = Schema::getIndexes('oauth_accounts');
        $hasColumns = static fn (array $columns): bool => array_any(
            $indexes,
            static fn (array $index): bool => array_map(strtolower(...), $index['columns']) === $columns,
        );

        $this->assertTrue(Schema::hasColumn('oauth_accounts', 'tenant_id'));
        $this->assertTrue($hasColumns(['tenant_id', 'owner_type', 'owner_id']));
        $this->assertTrue($hasColumns(['tenant_id', 'provider', 'provider_account_id']));
        $this->assertFalse($hasColumns(['tenant_id']));
    }

    public function testResponseCacheIsolatesTenantsIncludingCustomKeysInvalidationClearAndCentral(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $connector = new NullConnector;
        $calls = 0;

        $mockClient = new MockClient([
            '*' => function () use (&$calls): MockResponse {
                ++$calls;

                return MockResponse::make(['call' => $calls, 'tenant' => $this->tenancy->tenantKey() ?? 'central']);
            },
        ]);

        // Both ordinary and identical custom-key requests are isolated across tenants and central.
        foreach ([new SaloonCachedRequest, new SaloonCustomKeyCachedRequest('shared-literal-key')] as $factoryRequest) {
            $firstResponse = $this->tenancy->forTenant($first, static fn () => $connector->send(clone $factoryRequest, $mockClient));
            $firstHit = $this->tenancy->forTenant($first, static fn () => $connector->send(clone $factoryRequest, $mockClient));
            $secondResponse = $this->tenancy->forTenant($second, static fn () => $connector->send(clone $factoryRequest, $mockClient));
            $secondHit = $this->tenancy->forTenant($second, static fn () => $connector->send(clone $factoryRequest, $mockClient));
            $centralResponse = $connector->send(clone $factoryRequest, $mockClient);
            $centralHit = $connector->send(clone $factoryRequest, $mockClient);

            $this->assertFalse($firstResponse->isCached());
            $this->assertTrue($firstHit->isCached());
            $this->assertSame($first->id, $firstHit->json('tenant'));

            $this->assertFalse($secondResponse->isCached());
            $this->assertTrue($secondHit->isCached());
            $this->assertSame($second->id, $secondHit->json('tenant'));

            $this->assertFalse($centralResponse->isCached());
            $this->assertTrue($centralHit->isCached());
            $this->assertSame('central', $centralHit->json('tenant'));

            // Invalidating under the first tenant refreshes only the first tenant's entry.
            $refreshedFirst = $this->tenancy->forTenant($first, static fn () => $connector->send((clone $factoryRequest)->invalidateCache(), $mockClient));
            $this->assertFalse($refreshedFirst->isCached());
            $this->assertNotSame($firstResponse->json('call'), $refreshedFirst->json('call'));

            $stillSecondHit = $this->tenancy->forTenant($second, static fn () => $connector->send(clone $factoryRequest, $mockClient));
            $this->assertTrue($stillSecondHit->isCached());
            $this->assertSame($secondResponse->json('call'), $stillSecondHit->json('call'));

            // Clearing under the first tenant clears only the first tenant's entry.
            $this->tenancy->forTenant($first, static fn () => $connector->clearCache(clone $factoryRequest));

            $afterClearFirst = $this->tenancy->forTenant($first, static fn () => $connector->send(clone $factoryRequest, $mockClient));
            $this->assertFalse($afterClearFirst->isCached());

            $stillSecondAfterClear = $this->tenancy->forTenant($second, static fn () => $connector->send(clone $factoryRequest, $mockClient));
            $this->assertTrue($stillSecondAfterClear->isCached());
            $this->assertSame($secondResponse->json('call'), $stillSecondAfterClear->json('call'));

            $stillCentralAfterClear = $connector->send(clone $factoryRequest, $mockClient);
            $this->assertTrue($stillCentralAfterClear->isCached());
            $this->assertSame($centralResponse->json('call'), $stillCentralAfterClear->json('call'));
        }
    }

    public function testApplicationCacheScopeCombinesWithTenantScopeAndPreservesUnmodifiedHashCentrallyOrWhenShared(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $appVersion = 'v1';

        Saloon::resolveCacheScopeUsing(static function () use (&$appVersion): string {
            return $appVersion;
        });

        $connector = new NullConnector;
        $calls = 0;
        $mockClient = new MockClient([
            '*' => static function () use (&$calls, &$appVersion): MockResponse {
                ++$calls;

                return MockResponse::make(['call' => $calls, 'version' => $appVersion]);
            },
        ]);

        // Different tenants under the same app scope stay isolated, and changing the app scope creates a distinct entry.
        $firstV1 = $this->tenancy->forTenant($first, static fn () => $connector->send(new SaloonCachedRequest, $mockClient));
        $secondV1 = $this->tenancy->forTenant($second, static fn () => $connector->send(new SaloonCachedRequest, $mockClient));
        $this->assertFalse($firstV1->isCached());
        $this->assertFalse($secondV1->isCached());
        $this->assertNotSame($firstV1->json('call'), $secondV1->json('call'));

        $appVersion = 'v2';
        $firstV2 = $this->tenancy->forTenant($first, static fn () => $connector->send(new SaloonCachedRequest, $mockClient));
        $this->assertFalse($firstV2->isCached());
        $this->assertSame('v2', $firstV2->json('version'));

        // Central and tenant-shared requests keep the exact unmodified CacheKey string-scope hash.
        $sharedRequest = new SaloonSharedAcrossTenantsRequest;
        $sharedResponse = $this->tenancy->forTenant($first, static fn () => $connector->send($sharedRequest, $mockClient));
        $this->assertFalse($sharedResponse->isCached());

        $pending = $connector->createPendingRequest($sharedRequest)->finalizeUri()->prepareBody();
        $expectedKey = (new CacheKey)->make($pending, [], null, 'v2');
        $this->assertNotNull($this->app->make(CacheFactory::class)->store('array')->get($expectedKey));
    }

    public function testSharesCacheAcrossTenantsAppliesToRequestsDirectCacheableAndConnectors(): void
    {
        $first = $this->tenant('first');
        $second = $this->tenant('second');
        $calls = 0;
        $mockClient = new MockClient([
            '*' => static function () use (&$calls): MockResponse {
                ++$calls;

                return MockResponse::make(['call' => $calls]);
            },
        ]);

        $connector = new NullConnector;

        // Request using HasCaching opting into cross-tenant sharing.
        $firstShared = $this->tenancy->forTenant($first, static fn () => $connector->send(new SaloonSharedAcrossTenantsRequest, $mockClient));
        $secondShared = $this->tenancy->forTenant($second, static fn () => $connector->send(new SaloonSharedAcrossTenantsRequest, $mockClient));
        $centralShared = $connector->send(new SaloonSharedAcrossTenantsRequest, $mockClient);

        $this->assertFalse($firstShared->isCached());
        $this->assertTrue($secondShared->isCached());
        $this->assertTrue($centralShared->isCached());
        $this->assertSame($firstShared->json('call'), $secondShared->json('call'));
        $this->assertSame($firstShared->json('call'), $centralShared->json('call'));

        // Request implementing Cacheable directly (without HasCaching) inherits base Request sharing hook.
        $directFirst = $this->tenancy->forTenant($first, static fn () => $connector->send(new SaloonDirectCacheableSharedRequest, $mockClient));
        $directSecond = $this->tenancy->forTenant($second, static fn () => $connector->send(new SaloonDirectCacheableSharedRequest, $mockClient));

        $this->assertFalse($directFirst->isCached());
        $this->assertTrue($directSecond->isCached());
        $this->assertSame($directFirst->json('call'), $directSecond->json('call'));

        // Cacheable Connector sharing across tenants applies to non-Cacheable requests...
        $sharedConnector = new SaloonSharedCacheConnector;
        $connectorFirst = $this->tenancy->forTenant($first, static fn () => $sharedConnector->send(new SaloonRelativeRequest, $mockClient));
        $connectorSecond = $this->tenancy->forTenant($second, static fn () => $sharedConnector->send(new SaloonRelativeRequest, $mockClient));

        $this->assertFalse($connectorFirst->isCached());
        $this->assertTrue($connectorSecond->isCached());
        $this->assertSame($connectorFirst->json('call'), $connectorSecond->json('call'));

        // ...while a Cacheable request with default tenant isolation takes precedence over the shared connector.
        $isolatedFirst = $this->tenancy->forTenant($first, static fn () => $sharedConnector->send(new SaloonRelativeCachedRequest, $mockClient));
        $isolatedSecond = $this->tenancy->forTenant($second, static fn () => $sharedConnector->send(new SaloonRelativeCachedRequest, $mockClient));

        $this->assertFalse($isolatedFirst->isCached());
        $this->assertFalse($isolatedSecond->isCached());
        $this->assertNotSame($isolatedFirst->json('call'), $isolatedSecond->json('call'));
    }

    /**
     * Create a tenant without unrelated provisioning services.
     */
    protected function tenant(string $slug, TenantStatus $status = TenantStatus::Active): Tenant
    {
        return Tenant::create(['name' => $slug, 'slug' => $slug, 'status' => $status, 'settings' => []]);
    }

    /**
     * Persist provider credentials through the owner's public relation.
     */
    protected function account(Tenant $tenant, string $token, bool $expired = false): OAuthAccount
    {
        return $this->tenancy->forTenant($tenant, fn () => $this->owner->oauthAccounts()->create([
            'provider' => 'example', 'access_token' => $token, 'refresh_token' => 'refresh-' . $token,
            'expires_at' => $expired ? CarbonImmutable::now()->subMinute() : CarbonImmutable::now()->addHour(),
        ]));
    }

    /**
     * Apply authentication through Saloon's normal pending-request path.
     */
    protected function authorization(Authenticator $authenticator): string
    {
        return (new NullConnector)->createPendingRequest((new SaloonTenantRequest)->authenticate($authenticator))->headers()['Authorization'];
    }
}

class SaloonAccountOwner extends Model
{
    use HasUuids;
    use HasOAuthAccounts;

    public bool $timestamps = false;

    protected array $guarded = [];
}

class SaloonTenantRequest extends Request
{
    protected Method $method = Method::GET;

    /**
     * Resolve a local-only test endpoint.
     */
    public function resolveEndpoint(): string
    {
        return 'https://provider.test/resource';
    }
}

class SaloonCachedRequest extends SaloonTenantRequest implements Cacheable
{
    use HasCaching;

    public function cacheFor(): DateInterval|DateTimeInterface|int
    {
        return 300;
    }
}

class SaloonCustomKeyCachedRequest extends SaloonCachedRequest
{
    public function __construct(private readonly string $customCacheKey)
    {
    }

    protected function cacheKey(PendingRequest $pendingRequest): ?string
    {
        return $this->customCacheKey;
    }
}

class SaloonSharedAcrossTenantsRequest extends SaloonCachedRequest
{
    public function resolveEndpoint(): string
    {
        return 'https://provider.test/shared-catalog';
    }

    protected function sharesCacheAcrossTenants(): bool
    {
        return true;
    }
}

class SaloonDirectCacheableSharedRequest extends SaloonTenantRequest implements Cacheable
{
    public function resolveEndpoint(): string
    {
        return 'https://provider.test/direct-cacheable-shared';
    }

    public function cacheFor(): DateInterval|DateTimeInterface|int
    {
        return 300;
    }

    public function cacheStore(): UnitEnum|string|null
    {
        return null;
    }

    protected function sharesCacheAcrossTenants(): bool
    {
        return true;
    }
}

class SaloonRelativeRequest extends Request
{
    protected Method $method = Method::GET;

    public function resolveEndpoint(): string
    {
        return '/connector-shared';
    }
}

class SaloonRelativeCachedRequest extends SaloonRelativeRequest implements Cacheable
{
    use HasCaching;

    public function resolveEndpoint(): string
    {
        return '/connector-isolated';
    }

    public function cacheFor(): DateInterval|DateTimeInterface|int
    {
        return 300;
    }
}

class SaloonSharedCacheConnector extends Connector implements Cacheable
{
    public function resolveBaseUrl(): string
    {
        return 'https://provider.test';
    }

    public function cacheFor(): DateInterval|DateTimeInterface|int
    {
        return 300;
    }

    public function cacheStore(): UnitEnum|string|null
    {
        return null;
    }

    protected function sharesCacheAcrossTenants(): bool
    {
        return true;
    }
}
