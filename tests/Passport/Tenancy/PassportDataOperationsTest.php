<?php

declare(strict_types=1);

namespace Hypervel\Tests\Passport\Tenancy;

use Hypervel\Config\Repository;
use Hypervel\Context\RequestContext;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Http\Request;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Integrations\Tenancy\Jobs\ProvisionPassportKeys;
use Hypervel\Passport\Integrations\Tenancy\Models\SharedClient;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantConsent;
use Hypervel\Passport\Integrations\Tenancy\Models\TenantToken;
use Hypervel\Passport\Passport;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Queue;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Actions\ArchiveTenant;
use Hypervel\Tenancy\Contracts\TenantImportFinalizer;
use Hypervel\Tenancy\Database\Archive\TenantArchivePath;
use Hypervel\Tenancy\Database\DataOperationLocks;
use Hypervel\Tenancy\Database\Export\TenantExporter;
use Hypervel\Tenancy\Database\Import\ImportDeliveryResult;
use Hypervel\Tenancy\Database\Import\TenantImportCursor;
use Hypervel\Tenancy\Database\Import\TenantImporter;
use Hypervel\Tenancy\Database\Purge\TenantExternalStatePurger;
use Hypervel\Tenancy\Database\Purge\TenantPurger;
use Hypervel\Tenancy\Enums\TenantImportStage;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantDataOperationException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Tests\Passport\Tenancy\Fixtures\User;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function array_filter;
use function array_values;
use function count;
use function hash;
use function str_starts_with;

class PassportDataOperationsTest extends PassportTestCase
{
    use VerifiesDoubles;

    // Each data set selects its own client and server schema.
    protected bool $migrateRefresh = true;

    /**
     * Configure the two independently supported schema layouts.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $shared = $this->providedData()[0] ?? true;
        $config = $app->make('config');
        $config->set([
            'passport.tenancy.clients' => $shared ? 'shared' : 'tenant',
            'passport.tenancy.servers' => $shared ? 'shared' : 'tenant',
            'passport.key_store' => $shared ? 'files' : 'database',
            'cache.default' => 'file',
            'tenancy.cache.store' => 'file',
            'tenancy.purge.grace_days' => 1,
            'tenancy.schema.global_tables' => [
                ...$config->array('tenancy.schema.global_tables'), 'users',
            ],
            'tenancy.schema.global_morphs' => [
                ['table' => 'tenant_access_grants', 'morph' => 'subject', 'alias' => User::class,
                    'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email']],
                ...($shared ? [] : [[
                    'table' => 'oauth_clients', 'morph' => 'owner', 'alias' => User::class,
                    'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email'],
                ]]),
            ],
            'queue.connections.tenancy-test' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-test',
            'tenancy.data_operations.queue' => 'tenancy-data',
            'filesystems.disks.tenancy-export' => ['driver' => 'local', 'root' => $app->storagePath('passport-export')],
            'tenancy.export.disk' => 'tenancy-export',
        ]);
    }

    /**
     * Remove the archive written under Testbench's isolated runtime.
     */
    protected function tearDownInCoroutine(): void
    {
        (new Filesystem)->deleteDirectory($this->app->storagePath('passport-export'));
        parent::tearDownInCoroutine();
    }

    #[DataProvider('clientLayouts')]
    public function testArchivesExcludeCredentialsAndPurgeInvalidatesOnlyTheirOwner(bool $shared): void
    {
        Queue::fake();
        $this->app->instance(DataOperationLocks::class, new DataOperationLocks(
            new Repository(['tenancy' => ['data_operations' => [
                ...config('tenancy.data_operations'),
                'lock_store' => 'array',
            ]]]),
            $this->app->make(CacheFactory::class),
        ));
        $tenancy = $this->app->make(TenancyManager::class);
        $clients = $this->app->make(ClientRepository::class);
        $tenants = [$this->tenant('first'), $this->tenant('second')];
        /** @var null|SharedClient $sharedClient */
        $sharedClient = $shared ? $clients->createClientCredentialsGrantClient('Shared') : null;
        $credentials = [];

        foreach ($tenants as $tenant) {
            $credentials[] = $tenancy->forTenant($tenant, function () use ($tenant, $sharedClient, $clients): array {
                $client = $sharedClient ?? $clients->createClientCredentialsGrantClient('Owned');
                if ($sharedClient !== null) {
                    $sharedClient->grantTenantAccess($tenant);
                } else {
                    $this->app->make(SigningKeyRepository::class)->create(2048);
                }
                $token = TenantToken::create([
                    'id' => Str::random(80), 'client_id' => $client->id, 'revoked' => false, 'scopes' => [],
                ]);
                $consent = TenantConsent::create([
                    'client_id' => $client->id, 'provider' => 'users', 'user_id' => (string) Str::uuid7(),
                    'scopes' => [], 'permissions' => [],
                ]);
                $pushed = Passport::pushedAuthorizationRequest()->newQuery()->create([
                    'id' => hash('sha256', Str::random(64)), 'client_id' => $client->id,
                    'parameters' => ['client_id' => $client->id, 'response_type' => 'code'], 'scopes' => [],
                    'redirect_uri' => 'https://app.example/callback', 'expires_at' => now()->addMinute(),
                ]);
                $this->assertNotNull(TenantToken::findToken($token->id));
                $this->assertNotNull($clients->find($client->id));

                return [$client, $token, $consent, $pushed];
            });
        }

        $this->app->make(TenantSettings::class)->set($tenants[0], 'region', 'east');
        $owner = $this->app->make(ArchiveTenant::class)->handle($tenants[0]);
        $path = TenantArchivePath::from('passport');
        $operation = (string) Str::uuid7();
        $asOf = CarbonImmutable::now();
        $candidate = null;
        $deliveries = 0;
        do {
            $export = $this->app->make(TenantExporter::class)->export(
                $owner->id,
                $operation,
                'tenancy-export',
                $path,
                $asOf,
                $candidate,
                $deliveries === 0,
            );
            $candidate = $export->manifest;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $export->completed);
        $manifest = $export->manifest;
        $tables = array_column($manifest->tables, 'name');
        $this->assertSame($shared ? ['oauth_client_tenant'] : ['oauth_clients'], array_values(array_filter(
            $tables,
            static fn (string $table): bool => str_starts_with($table, 'oauth_'),
        )));

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->expects('deleteExternalState');
        $this->app->instance(TenantExternalStatePurger::class, $externalState);
        $this->travelTo($owner->purge_eligible_at->addSecond());
        RequestContext::set(Request::create('/before-purge'));
        foreach ($credentials as [$client, $token]) {
            $this->assertNotNull(TenantToken::findToken($token->id));
            $this->assertNotNull($clients->find($client->id));
        }
        $purge = $this->app->make(TenantPurger::class)->purge($owner->id, (string) Str::uuid7(), initial: true);
        $this->assertTrue($purge->completed);
        RequestContext::set(Request::create('/after-purge'));
        $this->assertNull(TenantToken::findToken($credentials[0][1]->id));
        $this->assertNotNull(TenantToken::findToken($credentials[1][1]->id));
        $this->assertNull(TenantConsent::find($credentials[0][2]->id));
        $this->assertNotNull(TenantConsent::find($credentials[1][2]->id));
        $this->assertSame($shared, Passport::pushedAuthorizationRequest()->newQuery()->whereKey($credentials[0][3]->id)->exists());
        $this->assertNotNull(Passport::pushedAuthorizationRequest()->newQuery()->find($credentials[1][3]->id));
        if ($shared) {
            $this->assertNotNull($clients->find($sharedClient->id));
            $this->assertFalse($sharedClient->belongsToTenant($owner));
            $this->assertTrue($sharedClient->belongsToTenant($tenants[1]));
        } else {
            $this->assertNull($clients->find($credentials[0][0]->id));
            $this->assertNotNull($clients->find($credentials[1][0]->id));
        }

        if (! $shared) {
            $failure = new RuntimeException('Setup failed after Passport');
            $keys = $this->app->make(SigningKeyRepository::class);
            $identities = [];
            $setup = Double::for(TenantImportFinalizer::class)->strict();
            $setup->expects('finalize')->times(3)->resolves(function () use ($tenancy, $keys, $owner, &$identities, $failure): void {
                $current = $tenancy->tenantOrFail();
                $this->assertSame($owner->id, $current->getTenantKey());
                $this->assertSame(TenantStatus::Provisioning, $current->getTenantStatus());
                $this->assertSame(['skipped_rows' => []], $current->import_finalization);
                $identity = $current->settings['passport']['keys_version'];
                $this->assertNotSame($owner->settings['passport']['keys_version'], $identity);
                $key = $keys->serverKeys()[0];
                $this->assertNotNull($key->privateKey);
                $identities[] = [$key->id, $identity];
                if (count($identities) < 3) {
                    throw $failure;
                }
            });
            $this->app->instance('test.after-passport', $setup);
            $this->app->tag('test.after-passport', TenantImportFinalizer::TAG);
        }

        $cursor = new TenantImportCursor;
        $operation = (string) Str::uuid7();
        $deliveries = 0;
        $importer = $this->app->make(TenantImporter::class);
        $deliver = static fn (string $operation, TenantImportCursor $cursor): ImportDeliveryResult => $importer->import(
            $owner->id,
            $operation,
            $manifest->hash(),
            'tenancy-export',
            $path,
            $cursor,
        );
        do {
            if (! $shared && $cursor->stage === TenantImportStage::Finalize) {
                // Redeliver the failed job, then start a new command on the same archive.
                for ($retry = 0; $retry < 2; ++$retry) {
                    $this->assertThrows(fn () => $deliver($operation, $cursor), static fn (RuntimeException $exception): bool => $exception === $failure);
                    $this->assertFalse(Tenant::findOrFail($owner->id)->isActive());
                }
                $operation = (string) Str::uuid7();
                $cursor = new TenantImportCursor;
            }
            $import = $deliver($operation, $cursor);
            $cursor = $import->cursor;
            $this->assertLessThan(100, ++$deliveries);
        } while (! $import->completed);

        $active = Tenant::findOrFail($owner->id);
        $this->assertTrue($active->isActive());
        $this->assertNull($active->import_finalization);
        $this->assertSame('east', $active->settings['region']);
        RequestContext::set(Request::create('/after-import'));
        $this->assertNull(TenantToken::findToken($credentials[0][1]->id));
        $this->assertNotNull(TenantToken::findToken($credentials[1][1]->id));
        $restored = $clients->find($credentials[0][0]->id);
        $this->assertNotNull($restored);
        $this->assertSame($credentials[0][0]->secret, $restored->secret);
        if ($shared) {
            // The denial primed right after purge must be evicted when oauth_client_tenant rows restore.
            $this->assertTrue($sharedClient->belongsToTenant($owner));
            $this->assertTrue($sharedClient->belongsToTenant($tenants[1]));
        } else {
            $this->assertSame(1, DB::table('oauth_signing_keys')->where('tenant_id', $owner->id)->count());
            $this->assertSame([$identities[0], $identities[0], $identities[0]], $identities);
            $this->assertSame($identities[0][1], $active->settings['passport']['keys_version']);
        }
        Queue::assertNotPushed(ProvisionPassportKeys::class);
    }

    /**
     * Cover tenant-owned and shared client registration lifecycles.
     */
    public static function clientLayouts(): array
    {
        return ['tenant clients and keys' => [false], 'shared clients and keys' => [true]];
    }

    public function testSharedClientArchiveImportFailsPreflightWhenDestinationClientIsMissing(): void
    {
        Queue::fake();
        $this->app->instance(DataOperationLocks::class, new DataOperationLocks(
            new Repository(['tenancy' => ['data_operations' => [
                ...config('tenancy.data_operations'),
                'lock_store' => 'array',
            ]]]),
            $this->app->make(CacheFactory::class),
        ));
        $clients = $this->app->make(ClientRepository::class);
        $tenant = $this->tenant('missing-client-target');
        /** @var SharedClient $sharedClient */
        $sharedClient = $clients->createClientCredentialsGrantClient('Shared');
        $sharedClient->grantTenantAccess($tenant);

        $owner = $this->app->make(ArchiveTenant::class)->handle($tenant);
        $path = TenantArchivePath::from('passport-missing-client');
        $operation = (string) Str::uuid7();
        $asOf = CarbonImmutable::now();
        $candidate = null;
        do {
            $export = $this->app->make(TenantExporter::class)->export(
                $owner->id,
                $operation,
                'tenancy-export',
                $path,
                $asOf,
                $candidate,
                $candidate === null,
            );
            $candidate = $export->manifest;
        } while (! $export->completed);

        $externalState = Double::for(TenantExternalStatePurger::class)->strict();
        $externalState->expects('deleteFiles');
        $externalState->expects('deleteExternalState');
        $this->app->instance(TenantExternalStatePurger::class, $externalState);
        $this->travelTo($owner->purge_eligible_at->addSecond());
        $this->assertTrue($this->app->make(TenantPurger::class)->purge($owner->id, (string) Str::uuid7(), initial: true)->completed);

        // Once the tenant's association is purged, removing the shared client simulates a missing destination target.
        DB::table('oauth_clients')->where('id', $sharedClient->id)->delete();

        $this->expectException(TenantDataOperationException::class);
        $this->expectExceptionMessage('oauth_client_tenant');

        $this->app->make(TenantImporter::class)->import(
            $owner->id,
            (string) Str::uuid7(),
            $export->manifest->hash(),
            'tenancy-export',
            $path,
            new TenantImportCursor,
        );
    }
}
