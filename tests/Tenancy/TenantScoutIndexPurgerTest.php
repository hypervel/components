<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy\TenantScoutIndexPurgerTest;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Scout;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Contracts\TenantExternalStateCleaner;
use Hypervel\Tenancy\Exceptions\TenantMismatchException;
use Hypervel\Tenancy\Integrations\Scout\ScoutConfiguration;
use Hypervel\Tenancy\Integrations\Scout\TenantScoutIndexPurger;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\Group;

use function iterator_to_array;

class TenantScoutIndexPurgerTest extends TestCase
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

        TenantScoutPurgeModel::$engine = null;
    }

    /**
     * Assert purge deletes the exact owner from the writable primary index.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testPurgesOnlyTheTenantFromThePrimaryIndex(): void
    {
        $engine = Double::for(AlgoliaEngine::class)->strict();
        $engine->expects('deleteByFilter')
            ->resolves(function (Builder $builder) use ($engine): void {
                // Simulate the engine's preparer call; the Scout integration suite covers the real path.
                Scout::prepareBuilder($builder, $engine);
                $this->assertSame('', $builder->query);
                $this->assertNull($builder->index);
                $this->assertSame([], $builder->options);
                $this->assertSame([
                    [
                        'field' => ScoutConfiguration::TENANT_FIELD,
                        'operator' => '=',
                        'value' => self::TENANT_KEY,
                    ],
                ], $builder->wheres);
            });

        $tenant = $this->tenant();
        $result = $this->app->make(TenancyManager::class)->forTenant(
            $tenant,
            fn () => $this->scoutCleanerUsing($engine)->clean($tenant),
        );

        $this->assertTrue($result->completed);
    }

    /**
     * Assert Scout rejects cleanup when the ambient tenant does not match.
     */
    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsCleanupForAMismatchedAmbientTenant(): void
    {
        $engine = Double::for(AlgoliaEngine::class)->strict();
        $engine->expects('deleteByFilter')
            ->resolves(function (Builder $builder) use ($engine): void {
                // Simulate the engine's preparer call; the Scout integration suite covers the real path.
                Scout::prepareBuilder($builder, $engine);
            });
        $target = $this->tenant();
        $ambient = $this->tenant(
            '018f89b4-8c37-7af8-a207-cc7ca9781392',
        );

        $this->expectException(TenantMismatchException::class);

        $this->app->make(TenancyManager::class)->forTenant(
            $ambient,
            fn () => $this->scoutCleanerUsing($engine)->clean($target),
        );
    }

    /**
     * Assert Typesense model filters cannot narrow tenant erasure.
     */
    public function testTypesensePurgeClearsModelFilterOption(): void
    {
        $engine = Double::for(TypesenseEngine::class)->strict();
        $engine->expects('deleteByFilter')
            ->with(Argument::capture($builder));

        $this->scoutCleanerUsing($engine)->clean($this->tenant());

        $this->assertSame(['filter_by' => ''], $builder->options);
        $this->assertSame(self::TENANT_KEY, $builder->wheres[0]['value']);
    }

    /**
     * Assert local engines need no external search cleanup.
     */
    public function testSkipsLocalScoutEngines(): void
    {
        $result = $this->scoutCleanerUsing(new NullEngine)->clean($this->tenant());

        $this->assertTrue($result->completed);
    }

    /**
     * Assert the integration contributes exactly one general cleaner.
     */
    public function testTagsOneExternalStateCleanerWhenScoutIsLoaded(): void
    {
        TenantScoutPurgeModel::$engine = new NullEngine;
        $cleaners = iterator_to_array(
            $this->app->tagged(TenantExternalStateCleaner::TAG),
        );

        $this->assertCount(1, $cleaners);
        $this->assertInstanceOf(TenantScoutIndexPurger::class, $cleaners[0]);
    }

    /**
     * Return Scout's cleaner with the given engine configured.
     */
    protected function scoutCleanerUsing(Engine $engine): TenantScoutIndexPurger
    {
        TenantScoutPurgeModel::$engine = $engine;
        config()->set('tenancy.scout.models', [
            TenantScoutPurgeModel::class => [
                'indexes' => ['hypervel_read_only_replica'],
            ],
        ]);
        foreach ($this->app->tagged(TenantExternalStateCleaner::TAG) as $cleaner) {
            if ($cleaner instanceof TenantScoutIndexPurger) {
                return $cleaner;
            }
        }

        $this->fail('The Scout external-state cleaner was not registered.');
    }

    /**
     * Create the tenant passed by the purger contract.
     */
    protected function tenant(string $tenantKey = self::TENANT_KEY): Tenant
    {
        return (new Tenant)->setRawAttributes([
            'id' => $tenantKey,
        ], true);
    }
}

class TenantScoutPurgeModel extends Model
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

    /**
     * Return the model's writable primary index.
     */
    public function indexableAs(): string
    {
        return 'hypervel_scout_purge_models';
    }
}
