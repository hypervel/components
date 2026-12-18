<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Tenancy\TenantSearchCredentialIssuerTest;

use Algolia\AlgoliaSearch\Api\SearchClient;
use DateTimeInterface;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Contracts\IssuesScopedSearchKeys;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Engines\TurbopufferEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Exceptions\ScoutException;
use Hypervel\Scout\Integrations\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Scout\Integrations\Tenancy\ScoutConfiguration;
use Hypervel\Scout\Integrations\Tenancy\TenantSearchCredentialIssuer;
use Hypervel\Scout\ScopedSearchKey;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Scout\Services\Turbopuffer\TurbopufferClient;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Scout\Fixtures\PartitionedScopedKeyEngine;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use Meilisearch\Client as MeilisearchClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Typesense\Client as TypesenseClient;

use function base64_decode;
use function explode;
use function json_decode;
use function parse_str;
use function str_repeat;
use function strlen;
use function strpos;
use function strtr;
use function substr;

class TenantSearchCredentialIssuerTest extends TestCase
{
    use VerifiesDoubles;

    private const string TENANT_KEY = '018f89b4-8c37-7af8-a207-cc7ca9781391';

    private const string PARENT_KEY = 'search-parent-key-123';

    private const int EXPIRES_AT = 2_000_000_000;

    /**
     * Get package providers.
     */
    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            ScoutServiceProvider::class,
        ];
    }

    /**
     * Reset the test model's engine and clock.
     */
    protected function setUp(): void
    {
        parent::setUp();

        TenantSearchCredentialModel::$engine = null;
        TenantSearchCredentialModel::$readIndex = null;
        CarbonImmutable::setTestNow(
            CarbonImmutable::createFromTimestampUTC(self::EXPIRES_AT - 300),
        );
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testIssuesAlgoliaSecuredSearchKey(): void
    {
        $engine = new AlgoliaEngine(
            Double::for(SearchClient::class)->strict(),
            config: [
                'id' => 'app-id',
                'secret' => 'write-admin-key',
                'search_key' => self::PARENT_KEY,
            ],
        );
        $this->configureIssuer($engine);
        $credentials = $this->issuer()->issue();
        $decoded = base64_decode($credentials->credential, true);
        $this->assertIsString($decoded);
        parse_str(substr($decoded, 64), $claims);

        $this->assertInstanceOf(ScopedSearchKey::class, $credentials);
        $this->assertSame('algolia', $credentials->driver);
        $this->assertSame(
            ScoutConfiguration::TENANT_FIELD . ":'" . self::TENANT_KEY . "'",
            $claims['filters'],
        );
        $this->assertSame(
            'hypervel_search_credentials,hypervel_tenant_search_credential_models',
            $claims['restrictIndices'],
        );
        $this->assertSame((string) self::EXPIRES_AT, $claims['validUntil']);
        $this->assertSame(['application_id' => 'app-id'], $credentials->configuration);
        $this->assertSame($credentials->toArray(), [
            'driver' => 'algolia',
            'credential' => $credentials->credential,
            'expires_at' => self::EXPIRES_AT,
            'indexes' => [
                'hypervel_search_credentials',
                'hypervel_tenant_search_credential_models',
            ],
            'configuration' => ['application_id' => 'app-id'],
        ]);
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testIssuesMeilisearchTenantToken(): void
    {
        $client = new MeilisearchClient('http://127.0.0.1:7700', 'write-admin-key');
        $engine = new MeilisearchEngine($client, config: [
            'host' => 'http://127.0.0.1:7700',
            'key' => 'write-admin-key',
            'search_key' => self::PARENT_KEY,
            'search_key_uid' => 'search-key-uid',
        ]);
        $this->configureIssuer($engine, [
            'hypervel_search_replica',
        ]);
        $credentials = $this->issuer()->issue();
        $payload = $this->decodeJwtPayload($credentials->credential);
        $filter = ScoutConfiguration::TENANT_FIELD . ' = "' . self::TENANT_KEY . '"';

        $this->assertSame('search-key-uid', $payload['apiKeyUid']);
        $this->assertSame([
            'hypervel_search_credentials' => ['filter' => $filter],
            'hypervel_tenant_search_credential_models' => ['filter' => $filter],
            'hypervel_search_replica' => ['filter' => $filter],
        ], $payload['searchRules']);
        $this->assertSame(self::EXPIRES_AT, $payload['exp']);
        $this->assertSame('meilisearch', $credentials->driver);
        $this->assertSame(
            ['host' => 'http://127.0.0.1:7700'],
            $credentials->configuration,
        );
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testIssuesTypesenseScopedSearchKey(): void
    {
        $nodes = [[
            'host' => '127.0.0.1',
            'port' => '8108',
            'protocol' => 'http',
            'api_key' => 'node-secret',
            'internal_label' => 'primary',
        ], [
            'host' => 'search.example.test',
            'port' => '443',
            'path' => '/typesense',
            'protocol' => 'https',
            'internal_label' => 'secondary',
        ]];
        $client = new TypesenseClient([
            'api_key' => 'write-admin-key',
            'nodes' => $nodes,
        ]);
        $engine = new TypesenseEngine($client, 1_000, [
            'search_key' => self::PARENT_KEY,
            'client-settings' => [
                'api_key' => 'write-admin-key',
                'nodes' => $nodes,
            ],
        ]);
        $this->configureIssuer($engine);
        TenantSearchCredentialModel::$readIndex = 'search_credentials_read';
        $credentials = $this->issuer()->issue();
        $decoded = base64_decode($credentials->credential, true);
        $this->assertIsString($decoded);
        $jsonOffset = strpos($decoded, '{');
        $this->assertNotFalse($jsonOffset);
        $claims = json_decode(
            substr($decoded, $jsonOffset),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertSame(
            ScoutConfiguration::TENANT_FIELD . ':=' . self::TENANT_KEY,
            $claims['filter_by'],
        );
        $this->assertTrue($claims['filter_curated_hits']);
        $this->assertSame(self::EXPIRES_AT, $claims['expires_at']);
        $this->assertSame('typesense', $credentials->driver);
        $this->assertSame([
            'hypervel_search_credentials',
            'search_credentials_read',
        ], $credentials->indexes);
        $this->assertSame(['nodes' => [[
            'host' => '127.0.0.1',
            'port' => '8108',
            'protocol' => 'http',
        ], [
            'host' => 'search.example.test',
            'port' => '443',
            'path' => '/typesense',
            'protocol' => 'https',
        ]]], $credentials->configuration);
    }

    public function testIssuesCredentialsForCustomCapabilityEngine(): void
    {
        $engine = Double::for(PartitionedScopedKeyEngine::class)->strict();
        $engine->expects('scopedSearchKey')
            ->times(1)
            ->resolves(static fn (
                string $filterField,
                string $filterValue,
                array $indexes,
                DateTimeInterface $expiresAt,
            ): ScopedSearchKey => new ScopedSearchKey(
                driver: 'custom',
                credential: "{$filterField}:{$filterValue}",
                expiresAt: $expiresAt->getTimestamp(),
                indexes: $indexes,
            ));
        $this->configureIssuer($engine);

        $credentials = $this->issuer()->issue();

        $this->assertSame('custom', $credentials->driver);
        $this->assertSame(ScoutConfiguration::TENANT_FIELD . ':' . self::TENANT_KEY, $credentials->credential);
        $this->assertSame(self::EXPIRES_AT, $credentials->expiresAt);
        $this->assertSame([
            'hypervel_search_credentials',
            'hypervel_tenant_search_credential_models',
        ], $credentials->indexes);
    }

    public function testRejectsTurbopufferCredentialIssuance(): void
    {
        $this->configureIssuer(
            new TurbopufferEngine(Double::for(TurbopufferClient::class)->strict()),
        );

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(IssuesScopedSearchKeys::class);

        $this->issuer()->issue();
    }

    public function testRequiresTenantContext(): void
    {
        $this->configureIssuer(
            new AlgoliaEngine(Double::for(SearchClient::class)->strict(), config: ['search_key' => self::PARENT_KEY]),
        );
        $this->app->make(TenancyManager::class)->forgetTenant();

        $this->expectException(TenantContextMissingException::class);

        $this->issuer()->issue();
    }

    public function testRejectsLandlordAndIneligibleTenants(): void
    {
        $this->configureIssuer(
            new AlgoliaEngine(Double::for(SearchClient::class)->strict(), config: ['search_key' => self::PARENT_KEY]),
        );

        foreach ([
            [Tenant::LANDLORD_KEY, TenantStatus::Active, 'landlord tenant'],
            [self::TENANT_KEY, TenantStatus::Suspended, 'must be Active'],
        ] as [$key, $status, $message]) {
            $this->establishTenant($key, $status);

            try {
                $this->issuer()->issue();
                $this->fail('Scout issued credentials to an ineligible tenant.');
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function testRejectsEmptyCredentialExposure(): void
    {
        $engine = new AlgoliaEngine(Double::for(SearchClient::class)->strict(), config: ['search_key' => self::PARENT_KEY]);
        $this->configureIssuer($engine);
        config()->set('scout.tenancy.credentials.models', []);

        $this->expectException(TenantScoutException::class);
        $this->expectExceptionMessage('at least one model');

        $this->issuer()->issue();
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsParentKeyEqualToConfiguredWriteKey(): void
    {
        $engine = new AlgoliaEngine(Double::for(SearchClient::class)->strict(), config: [
            'secret' => self::PARENT_KEY,
            'search_key' => self::PARENT_KEY,
        ]);
        $this->configureIssuer($engine);

        $this->expectException(ScoutException::class);
        $this->expectExceptionMessage('[scout.algolia.search_key] must be a search-only parent key and must differ from [scout.algolia.secret].');

        $this->issuer()->issue();
    }

    #[DataProvider('credentialDriversAndMissingValues')]
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsMissingParentKey(
        string $driver,
        mixed $parentKey,
    ): void {
        $engine = match ($driver) {
            'algolia' => new AlgoliaEngine(Double::for(SearchClient::class)->strict(), config: ['search_key' => $parentKey]),
            'meilisearch' => new MeilisearchEngine(
                Double::for(MeilisearchClient::class)->strict(),
                config: ['search_key' => $parentKey],
            ),
            'typesense' => new TypesenseEngine(
                Double::for(TypesenseClient::class)->strict(),
                1_000,
                ['search_key' => $parentKey],
            ),
        };
        $this->configureIssuer($engine);

        $this->expectException(ScoutException::class);
        $this->expectExceptionMessage('must contain a search-only parent key');

        $this->issuer()->issue();
    }

    /**
     * Return every credential driver with missing and empty key values.
     */
    public static function credentialDriversAndMissingValues(): array
    {
        return [
            ['algolia', null],
            ['algolia', ''],
            ['meilisearch', null],
            ['meilisearch', ''],
            ['typesense', null],
            ['typesense', ''],
        ];
    }

    #[DataProvider('missingValues')]
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsMissingMeilisearchParentKeyUid(mixed $uid): void
    {
        $engine = new MeilisearchEngine(
            Double::for(MeilisearchClient::class)->strict(),
            config: [
                'search_key' => self::PARENT_KEY,
                'search_key_uid' => $uid,
            ],
        );
        $this->configureIssuer($engine);

        $this->expectException(ScoutException::class);
        $this->expectExceptionMessage('matching search-only parent key UID');

        $this->issuer()->issue();
    }

    /**
     * Return values that do not declare a configuration secret.
     */
    public static function missingValues(): array
    {
        return [
            [null],
            [''],
        ];
    }

    /**
     * Configure one direct-search credential driver.
     *
     * @param list<string> $additionalIndexes
     */
    protected function configureIssuer(
        Engine $engine,
        array $additionalIndexes = [],
    ): void {
        TenantSearchCredentialModel::$engine = $engine;
        config()->set([
            'scout.tenancy.models' => [
                TenantSearchCredentialModel::class => [
                    'indexes' => $additionalIndexes,
                ],
            ],
            'scout.tenancy.credentials.models' => [
                TenantSearchCredentialModel::class,
            ],
        ]);
        $this->establishTenant(self::TENANT_KEY, TenantStatus::Active);
    }

    /**
     * Establish a tenant with the given lifecycle status.
     */
    protected function establishTenant(string $key, TenantStatus $status): void
    {
        $tenant = (new Tenant)->newInstance([], true)->setRawAttributes([
            'id' => $key,
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => $status->value,
            'settings' => '{}',
        ], true);

        $this->app->make(TenancyManager::class)->setTenant($tenant);
    }

    /**
     * Return the credential issuer.
     */
    protected function issuer(): TenantSearchCredentialIssuer
    {
        return $this->app->make(TenantSearchCredentialIssuer::class);
    }

    /**
     * Decode a JWT payload without verifying its locally generated signature.
     *
     * @return array<string, mixed>
     */
    protected function decodeJwtPayload(string $token): array
    {
        $payload = explode('.', $token)[1];
        $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
        $this->assertIsString($decoded);

        return json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
    }
}

class TenantSearchCredentialModel extends Model
{
    use Searchable {
        searchableAs as protected defaultSearchableAs;
    }
    use TenantScoped;

    public static ?Engine $engine = null;

    public static ?string $readIndex = null;

    /**
     * Return the model's search engine.
     */
    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }

    /**
     * Return the model's search target.
     */
    public function searchableAs(): string
    {
        return static::$readIndex ?? $this->defaultSearchableAs();
    }

    /**
     * Return the model's primary index.
     */
    public function indexableAs(): string
    {
        return 'hypervel_search_credentials';
    }
}
