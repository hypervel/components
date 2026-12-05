<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\ScoutIntegrationTest;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Scout;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Enums\TenantStatus;
use Hypervel\Tenancy\Exceptions\TenantContextMissingException;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Tenancy\Integrations\Scout\ScoutConfiguration;
use Hypervel\Tenancy\Integrations\Scout\ScoutIntegration;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\Group;

class ScoutIntegrationTest extends TestCase
{
    use VerifiesDoubles;

    private const string TENANT_KEY = '018f89b4-8c37-7af8-a207-cc7ca9781391';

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
     * Reset the test model's engine.
     */
    protected function setUp(): void
    {
        parent::setUp();

        ScoutIntegrationModel::$engine = null;
        ScoutUnscopedIntegrationModel::$engine = null;
    }

    /**
     * Assert terminal preparation injects and deduplicates the owner equality.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testPreparesExternalBuilderForCurrentTenant(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $queryCallback = static fn (): null => null;
        $builder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->where('status', 'active')
            ->where(ScoutConfiguration::TENANT_FIELD, self::TENANT_KEY)
            ->where(ScoutConfiguration::TENANT_FIELD, self::TENANT_KEY)
            ->query($queryCallback);

        Scout::prepareBuilder($builder, $engine);

        $this->assertSame([
            [
                'field' => 'status',
                'operator' => '=',
                'value' => 'active',
            ],
            [
                'field' => ScoutConfiguration::TENANT_FIELD,
                'operator' => '=',
                'value' => self::TENANT_KEY,
            ],
        ], $builder->wheres);
        $this->assertSame($queryCallback, $builder->queryCallback);
    }

    /**
     * Assert a caller cannot name a different owner equality.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsConflictingTenantEquality(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $builder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->where(
                ScoutConfiguration::TENANT_FIELD,
                '018f89b4-8c37-7af8-a207-cc7ca9781392',
            );

        $this->expectException(TenantMismatchException::class);

        Scout::prepareBuilder($builder, $engine);
    }

    /**
     * Assert a prepared Builder explains how to search under another tenant.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testReexecutingPreparedBuilderForAnotherTenantFailsWithFreshSearchRemediation(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $builder = new Builder(new ScoutIntegrationModel, 'release');
        Scout::prepareBuilder($builder, $engine);
        $this->establishTenant('018f89b4-8c37-7af8-a207-cc7ca9781392');

        $this->expectException(TenantMismatchException::class);
        $this->expectExceptionMessage('build a fresh search for each tenant');

        Scout::prepareBuilder($builder, $engine);
    }

    /**
     * Assert the reserved owner dimension cannot use non-equality filters.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsNonEqualityTenantFilter(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $builder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->where(ScoutConfiguration::TENANT_FIELD, '!=', self::TENANT_KEY);

        $this->expectException(TenantScoutException::class);
        $this->expectExceptionMessage('exactly one [__tenant_id] equality');

        Scout::prepareBuilder($builder, $engine);
    }

    /**
     * Assert set-valued owner filters are rejected in either direction.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsSetValuedTenantFilters(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();

        foreach (['whereIn', 'whereNotIn'] as $method) {
            $builder = new Builder(new ScoutIntegrationModel, 'release');
            $builder->{$method}(
                ScoutConfiguration::TENANT_FIELD,
                [self::TENANT_KEY],
            );

            try {
                Scout::prepareBuilder($builder, $engine);
                $this->fail("Scout [{$method}] accepted the reserved tenant field.");
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString(
                    'exactly one [__tenant_id] equality',
                    $exception->getMessage(),
                );
            }
        }
    }

    /**
     * Assert raw callbacks require the explicit global bypass.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRawCallbacksRequireTenantScopeBypass(): void
    {
        $engine = $this->initializeExternalScout();
        $this->establishTenant();
        $callback = static fn (): array => [];
        $builder = new Builder(new ScoutIntegrationModel, 'release', $callback);

        try {
            Scout::prepareBuilder($builder, $engine);
            $this->fail('Scout accepted a raw callback in tenant scope.');
        } catch (TenantScoutException $exception) {
            $this->assertStringContainsString(
                'raw engine callback',
                $exception->getMessage(),
            );
        }

        $this->app->make(TenancyManager::class)->withoutTenantScope(
            function () use ($builder, $engine): void {
                Scout::prepareBuilder($builder, $engine);

                $this->assertSame([], $builder->wheres);
            },
        );
    }

    /**
     * Assert external searches require an ambient tenant.
     */
    public function testExternalSearchRequiresTenantContext(): void
    {
        $engine = $this->initializeExternalScout();

        $this->expectException(TenantContextMissingException::class);

        Scout::prepareBuilder(
            new Builder(new ScoutIntegrationModel, 'release'),
            $engine,
        );
    }

    /**
     * Assert local engines retain Scout's stock query behavior.
     */
    public function testLocalEngineDoesNotRequireDeclarationOrContext(): void
    {
        $builder = (new Builder(new ScoutIntegrationModel, 'release'))
            ->where('status', 'active');
        $engine = new NullEngine;

        Scout::prepareBuilder($builder, $engine);

        $this->assertSame([
            [
                'field' => 'status',
                'operator' => '=',
                'value' => 'active',
            ],
        ], $builder->wheres);
    }

    /**
     * Assert undeclared tenant models fail at every external model boundary.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testUndeclaredExternalModelFailsLoudly(): void
    {
        $engine = new AlgoliaEngine(Double::for(SearchClient::class)->strict());
        ScoutIntegrationModel::$engine = $engine;
        $this->app->make(ScoutIntegration::class)->initialize();
        $model = (new ScoutIntegrationModel)->setRawAttributes([
            'tenant_id' => self::TENANT_KEY,
        ], true);

        foreach ([
            static fn () => Scout::prepareBuilder(
                new Builder($model, 'release'),
                $engine,
            ),
            static fn () => Scout::prepareSearchableDocument(
                [],
                $model,
                $engine,
            ),
            static fn () => Scout::guardModelFlush($model, $engine, true),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Scout accepted an undeclared tenant model.');
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString(
                    'is not declared',
                    $exception->getMessage(),
                );
            }
        }
    }

    /**
     * Assert ordinary external Scout models retain stock behavior.
     */
    public function testUnscopedExternalModelIsNotChanged(): void
    {
        $engine = new AlgoliaEngine(Double::for(SearchClient::class)->strict());
        ScoutUnscopedIntegrationModel::$engine = $engine;
        $this->app->make(ScoutIntegration::class)->initialize();
        $model = new ScoutUnscopedIntegrationModel;
        $builder = (new Builder($model, 'release'))->where(
            'status',
            'active',
        );
        $document = ['name' => 'Release'];

        Scout::prepareBuilder($builder, $engine);

        $this->assertCount(1, $builder->wheres);
        $this->assertSame(
            $document,
            Scout::prepareSearchableDocument(
                $document,
                $model,
                $engine,
            ),
        );
        Scout::guardModelFlush($model, $engine, false);
    }

    /**
     * Assert final external documents derive ownership from the model.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testExternalDocumentOwnerCannotBeOmittedOrSpoofed(): void
    {
        $engine = $this->initializeExternalScout();
        $model = (new ScoutIntegrationModel)->setRawAttributes([
            'tenant_id' => self::TENANT_KEY,
        ], true);

        $document = Scout::prepareSearchableDocument([
            'name' => 'Release',
            ScoutConfiguration::TENANT_FIELD => 'spoofed',
        ], $model, $engine);

        $this->assertSame(self::TENANT_KEY, $document[ScoutConfiguration::TENANT_FIELD]);

        foreach ([null, '', 42] as $tenantKey) {
            $model->setRawAttributes(['tenant_id' => $tenantKey], true);

            try {
                Scout::prepareSearchableDocument([], $model, $engine);
                $this->fail('Scout accepted a document without a valid tenant owner.');
            } catch (TenantScoutException $exception) {
                $this->assertStringContainsString(
                    'non-empty string [tenant_id]',
                    $exception->getMessage(),
                );
            }
        }
    }

    /**
     * Assert local documents retain their application-owned shape.
     */
    public function testLocalDocumentIsNotStamped(): void
    {
        $document = ['name' => 'Release'];

        $this->assertSame(
            $document,
            Scout::prepareSearchableDocument(
                $document,
                new ScoutIntegrationModel,
                new NullEngine,
            ),
        );
    }

    /**
     * Assert an external shared index needs an explicit global flush.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testExternalFlushRequiresForceOrTenantScopeBypass(): void
    {
        $engine = $this->initializeExternalScout();
        $model = new ScoutIntegrationModel;

        try {
            Scout::guardModelFlush($model, $engine, false);
            $this->fail('Scout accepted an unforced shared-index flush.');
        } catch (TenantScoutException $exception) {
            $this->assertStringContainsString(
                'would flush its shared index',
                $exception->getMessage(),
            );
        }

        Scout::guardModelFlush($model, $engine, true);

        $this->app->make(TenancyManager::class)->withoutTenantScope(
            static fn () => Scout::guardModelFlush($model, $engine, false),
        );

        Scout::guardModelFlush($model, new NullEngine, false);
    }

    /**
     * Initialize the integration with one declared external model.
     */
    protected function initializeExternalScout(): AlgoliaEngine
    {
        $engine = new AlgoliaEngine(Double::for(SearchClient::class)->strict());
        ScoutIntegrationModel::$engine = $engine;
        config()->set('tenancy.scout.models', [
            ScoutIntegrationModel::class => [],
        ]);
        $this->app->make(ScoutIntegration::class)->initialize();

        return $engine;
    }

    /**
     * Establish an active ordinary tenant.
     */
    protected function establishTenant(string $key = self::TENANT_KEY): void
    {
        $tenant = (new Tenant)->newInstance([], true)->setRawAttributes([
            'id' => $key,
            'name' => 'Acme',
            'slug' => 'acme',
            'status' => TenantStatus::Active->value,
            'settings' => '{}',
        ], true);

        $this->app->make(TenancyManager::class)->setTenant($tenant);
    }
}

class ScoutIntegrationModel extends Model
{
    use Searchable;
    use TenantScoped;

    public static ?Engine $engine = null;

    /**
     * Return the model's search engine.
     */
    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }
}

class ScoutUnscopedIntegrationModel extends Model
{
    use Searchable;

    public static ?Engine $engine = null;

    /**
     * Return the model's search engine.
     */
    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }
}
