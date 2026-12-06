<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use DateInterval;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\QueryException;
use Hypervel\Http\Request;
use Hypervel\Passport\Bridge\ParsedKey;
use Hypervel\Passport\ClientRepository;
use Hypervel\Passport\Contracts\ServerSettingsResolver;
use Hypervel\Passport\Events\AuthorizationUserResolved;
use Hypervel\Passport\Passport;
use Hypervel\Passport\ServerFactory;
use Hypervel\Passport\SigningKeyRepository;
use Hypervel\Passport\StoredServerKey;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Integrations\Passport\PassportIntegration;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tenancy\TenantSettings;
use Hypervel\Tests\Tenancy\Fixtures\Passport\PushedAuthorizationRequest;
use Hypervel\Tests\Tenancy\Fixtures\Passport\SigningKey;
use Hypervel\Tests\Tenancy\Fixtures\Passport\User;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function array_column;

class PassportSigningKeysTest extends PassportTestCase
{
    /**
     * Configure separate database key sets with shared file locks.
     */
    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);
        $app->make('config')->set([
            'tenancy.passport.servers' => 'tenant',
            'passport.key_store' => 'database',
            'cache.default' => 'file',
            'tenancy.cache.store' => 'file',
        ]);
        Passport::useSigningKeyModel(SigningKey::class);
        Passport::usePushedAuthorizationRequestModel(PushedAuthorizationRequest::class);
    }

    public function testSettingsUseTheCurrentSnapshotAndPreserveStoredKeyIdentity(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $resolver = $this->app->make(ServerSettingsResolver::class);
        $initial = $resolver->current();
        $key = $this->app->make(SigningKeyRepository::class)->create(2048);
        $created = $resolver->current();
        $this->assertNotSame($initial, $created);
        $this->assertSame($tenant->id, $key->tenant_id);
        $settings = $resolver->resolve($created);
        $this->assertInstanceOf(StoredServerKey::class, $settings->keys[0]);
        $this->assertSame($key->id, $settings->keys[0]->id);

        $this->app->make(TenantSettings::class)->set($tenant, 'passport.tokens_expire_in', 'PT1H');
        $this->app->make(TenantSettings::class)->set($tenant, 'passport.issuer', 'https://owner.example');
        $this->app->make(TenantSettings::class)->set($tenant, 'passport.resources', ['https://api.example' => 'API']);
        $this->app->make(TenantSettings::class)->set($tenant, 'passport.dpop_tokens_expire_in', 'PT5M');
        $this->app->make(TenantSettings::class)->set($tenant, 'passport.dpop_replay_protection', false);
        $updated = $resolver->current();
        $this->assertNotSame($created, $updated);
        $settings = $resolver->resolve($updated);
        $this->assertEquals(new DateInterval('PT1H'), $settings->tokensExpireIn);
        $this->assertSame('https://owner.example', $settings->issuer);
        $this->assertSame(['https://api.example' => 'API'], $settings->resources);
        $this->assertEquals(new DateInterval('PT5M'), $settings->dpopTokensExpireIn);
        $this->assertFalse($settings->dpopReplayProtection);
        $this->assertSame(0, $settings->metadataCacheLifetime);

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertSame($updated, $resolver->current());
            $this->assertSame($updated, $resolver->current());
            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }
    }

    public function testFailedKeyMutationRollsBackItsSettingsRevision(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $keys = $this->app->make(SigningKeyRepository::class);
        $keys->create(2048);
        $resolver = $this->app->make(ServerSettingsResolver::class);
        $before = $resolver->current();
        $storedSettings = $tenant->fresh()->settings;
        $failure = new RuntimeException('Application rejected the key.');
        SigningKey::created(static function () use ($failure): void {
            throw $failure;
        });

        try {
            $keys->rotate(2048);
            $this->fail('The key mutation must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame(1, SigningKey::count());
        $this->assertSame($storedSettings, $tenant->fresh()->settings);
        $this->assertSame($before, $resolver->current());
    }

    public function testImportAndEmergencyRevocationPublishNewRevisions(): void
    {
        $tenant = $this->tenant('owner');
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->setTenant($tenant);
        $keys = $this->app->make(SigningKeyRepository::class);
        $original = $keys->create(2048);
        $resolver = $this->app->make(ServerSettingsResolver::class);
        $before = $resolver->current();
        $imported = $keys->import(self::$keys['private']);
        $afterImport = $resolver->current();
        $this->assertNotSame($before, $afterImport);
        $this->assertSame($tenant->id, $imported->tenant_id);
        $this->assertGreaterThan($original->activates_at, $imported->activates_at);
        $originalId = ParsedKey::fromPublicKey($original->public_key)->getKeyId();
        $this->assertTrue($keys->revoke($originalId, 2048));
        $this->assertNotSame($afterImport, $resolver->current());
        $this->assertNull($original->fresh());
        $this->assertNotNull($imported->fresh());
        $this->assertNotContains($originalId, array_column($this->app->make(ServerFactory::class)->jwks()['keys'], 'kid'));
    }

    #[DataProvider('invalidSettings')]
    public function testMalformedTenantSettingsHaveActionableErrors(mixed $settings, string $message): void
    {
        $tenant = $this->tenant('owner');
        $tenant->settings = ['passport' => $settings];
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $resolver = $this->app->make(ServerSettingsResolver::class);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->app->make(PassportIntegration::class)->captureAuthorization(new AuthorizationUserResolved(
            Request::create('/'),
            [],
            new User,
            'users',
            'web',
            Passport::client(),
            [],
            new AuthorizationRequest,
        ));
        $resolver->resolve($resolver->current());
    }

    /**
     * Cover settings supplied through application dashboards.
     */
    public static function invalidSettings(): array
    {
        return [
            'non-object settings' => ['invalid', 'Tenant passport settings'],
            'malformed consent duration' => [['remember_consent_for' => 'one day'], 'passport.remember_consent_for'],
            'numeric consent duration' => [['remember_consent_for' => 60], 'passport.remember_consent_for'],
            'malformed duration' => [['tokens_expire_in' => 'one hour'], 'passport.tokens_expire_in'],
            'numeric duration' => [['refresh_tokens_expire_in' => 3600], 'passport.refresh_tokens_expire_in'],
            'settings list' => [[600], 'Tenant passport settings'],
            'non-string description' => [['scopes' => ['read' => true]], 'passport.scopes'],
            'non-string issuer' => [['issuer' => false], 'passport.issuer'],
            'resource list' => [['resources' => ['https://api.example']], 'passport.resources'],
            'non-boolean replay policy' => [['dpop_replay_protection' => 'false'], 'passport.dpop_replay_protection'],
            'numeric proof-token lifetime' => [['dpop_tokens_expire_in' => 300], 'passport.dpop_tokens_expire_in'],
        ];
    }

    #[TestWith(['0'])]
    #[TestWith(['123'])]
    public function testNumericScopeNamesAreAccepted(string $scope): void
    {
        $tenant = $this->tenant('owner');
        $tenant->settings = ['passport' => ['scopes' => [$scope => 'Read resources']]];
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $this->assertTrue(Passport::hasScope($scope));
        $this->assertSame('Read resources', Passport::scopesFor([$scope])[0]->description);
    }

    public function testNullOverridesUsePassportDefaultsAndOmitTheIssuer(): void
    {
        $tenant = $this->tenant('owner');
        $tenant->settings = ['passport' => ['tokens_expire_in' => null, 'issuer' => null]];
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $resolver = $this->app->make(ServerSettingsResolver::class);
        $settings = $resolver->resolve($resolver->current());

        $this->assertNull($settings->tokensExpireIn);
        $this->assertNull($settings->issuer);
        $this->assertSame([], $settings->scopes);
        $this->assertSame([], $settings->resources);
        $this->assertNull($settings->dpopTokensExpireIn);
        $this->assertNull($settings->dpopReplayProtection);
    }

    public function testSettingsCannotBeSelectedWithoutATenant(): void
    {
        $this->expectException(TenantContextMissingException::class);
        $this->app->make(ServerSettingsResolver::class)->current();
    }

    public function testRotationRefreshesIndependentFactoriesWhileRetentionWritesKeepTheIdentifier(): void
    {
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
        $tenant = $this->tenant('owner');
        $this->app->make(TenancyManager::class)->setTenant($tenant);
        $keys = $this->app->make(SigningKeyRepository::class);
        $key = $keys->create(2048);
        $tenancy = $this->app->make(TenancyManager::class);
        $tenancy->forgetTenant();
        $tenancy->setTenantByKey($tenant->id);
        $resolver = $this->app->make(ServerSettingsResolver::class);
        $identifier = $resolver->current();
        $first = $this->app->build(ServerFactory::class);
        $second = $this->app->build(ServerFactory::class);
        $original = $first->signingKey(new DateInterval('PT1H'))->getKeyId();
        $this->assertSame(3600, $key->fresh()->max_token_lifetime);
        $this->assertSame($identifier, $resolver->current());
        $this->assertSame($original, $second->signingKey(new DateInterval('PT1H'))->getKeyId());
        $replacement = $keys->rotate(2048);

        $tenancy->forgetTenant();
        $tenancy->setTenantByKey($tenant->id);
        $this->assertNotSame($identifier, $resolver->current());
        $this->assertCount(2, $first->jwks()['keys']);
        $this->assertSame($first->jwks(), $second->jwks());
        $this->assertSame($original, $first->entry()->signingKey(CarbonImmutable::now())->getKeyId());
        $this->travelTo($replacement->activates_at->addSecond());
        $this->assertNotSame($original, $first->entry()->signingKey(CarbonImmutable::now())->getKeyId());
        $this->assertSame($first->jwks(), $second->jwks());
        $keys->prune();
        $this->assertNotNull($key->fresh());
        $this->travelTo($replacement->activates_at->addHour()->addSecond());
        $beforePrune = $resolver->current();
        $keys->prune();
        $this->assertNull($key->fresh());
        $this->assertSame($beforePrune, $resolver->current());
    }

    public function testTenantClientAndKeySchemaRejectsCrossTenantReferences(): void
    {
        config([
            'tenancy.schema.global_tables' => [...config()->array('tenancy.schema.global_tables'), 'users'],
            'tenancy.schema.global_morphs' => [
                ['table' => 'oauth_clients', 'morph' => 'owner', 'alias' => User::class, 'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email']],
                ['table' => 'tenant_access_grants', 'morph' => 'subject', 'alias' => User::class, 'target_table' => 'users', 'target_key' => 'id', 'compatibility_columns' => ['email']],
            ],
            'queue.connections.tenancy-data' => ['driver' => 'redis', 'retry_after' => 3900],
            'tenancy.data_operations.connection' => 'tenancy-data',
            'tenancy.data_operations.queue' => 'tenancy-data',
        ]);
        $this->artisan('tenancy:schema:check')->assertSuccessful();
        $owner = $this->tenant('owner');
        $other = $this->tenant('other');
        $client = $this->app->make(TenancyManager::class)->forTenant($owner, fn () => $this->app
            ->make(ClientRepository::class)->createClientCredentialsGrantClient('App'));

        $this->expectException(QueryException::class);
        DB::table('oauth_access_tokens')->insert([
            'id' => Str::random(80),
            'tenant_id' => $other->id,
            'client_id' => $client->id,
            'revoked' => false,
        ]);
    }
}
