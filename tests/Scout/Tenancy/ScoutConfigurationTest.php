<?php

declare(strict_types=1);

namespace Hypervel\Tests\Scout\Tenancy\ScoutConfigurationTest;

use Algolia\AlgoliaSearch\Api\SearchClient;
use Closure;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelDiscovery;
use Hypervel\Scout\Builder;
use Hypervel\Scout\Contracts\ConfiguresFilterAttributes;
use Hypervel\Scout\Contracts\DeletesByFilter;
use Hypervel\Scout\Contracts\IssuesScopedSearchKeys;
use Hypervel\Scout\Contracts\PreparesPartitionedSearch;
use Hypervel\Scout\Contracts\SearchableInterface;
use Hypervel\Scout\Engines\AlgoliaEngine;
use Hypervel\Scout\Engines\Engine;
use Hypervel\Scout\Engines\MeilisearchEngine;
use Hypervel\Scout\Engines\NullEngine;
use Hypervel\Scout\Engines\TurbopufferEngine;
use Hypervel\Scout\Engines\TypesenseEngine;
use Hypervel\Scout\Integrations\Tenancy\Exceptions\TenantScoutException;
use Hypervel\Scout\Integrations\Tenancy\ScoutConfiguration;
use Hypervel\Scout\ScoutServiceProvider;
use Hypervel\Scout\Searchable;
use Hypervel\Scout\Services\Turbopuffer\TurbopufferClient;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Tenancy\Concerns\TenantScoped;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tests\Scout\Fixtures\PartitionedEngine;
use Hypervel\Tests\Scout\Fixtures\PartitionedSettingsEngine;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use LogicException;
use Meilisearch\Client as MeilisearchClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Typesense\Client as TypesenseClient;

use function array_keys;
use function file_put_contents;

class ScoutConfigurationTest extends TestCase
{
    use VerifiesDoubles;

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
     * Reset test-model engines.
     */
    protected function setUp(): void
    {
        parent::setUp();

        ScoutConfigurationModel::$engine = null;
        ScoutConfigurationOtherModel::$engine = null;
        ScoutConfigurationDistinctReadModel::$engine = null;
        ScoutConfigurationEmptyReadModel::$engine = null;
        ScoutConfigurationEqualUnprefixedModel::$engine = null;
        ScoutDiscoveryModel::$engine = null;
    }

    public function testAcceptsTraitOnlyModelDeclarations(): void
    {
        $engine = $this->algoliaEngine();
        ScoutConfigurationModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
        ]);
        config()->set('scout.tenancy.credentials.models', [
            ScoutConfigurationModel::class,
        ]);

        $this->assertNotInstanceOf(SearchableInterface::class, new ScoutConfigurationModel);

        $configuration = $this->app->make(ScoutConfiguration::class);
        $configuration->validate();

        $this->assertSame(
            [ScoutConfigurationModel::class],
            array_keys($configuration->declaredModels()),
        );
        $this->assertSame(
            [
                'scout_configuration_models',
                'hypervel_scout_configuration_models',
            ],
            $configuration->resolveCredentialTarget()['indexes'] ?? null,
        );
    }

    public function testRejectsListFormModelDeclarations(): void
    {
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must name an Eloquent model class');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testRejectsAbstractModelDeclarations(): void
    {
        config()->set('scout.tenancy.models', [
            ScoutConfigurationAbstractModel::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must be instantiable');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testRejectsModelWithoutSearchableTrait(): void
    {
        $model = Double::for(ScoutConfigurationContractOnlyModel::class)->strict();
        $class = $model::class;
        config()->set('scout.tenancy.models', [$class => []]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(Searchable::class);

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testRejectsModelWithoutTenantScope(): void
    {
        config()->set('scout.tenancy.models', [
            ScoutConfigurationUnscopedModel::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(TenantScoped::class);

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testRequiresAdditionalIndexesToIncludeScoutPrefix(): void
    {
        ScoutConfigurationModel::$engine = new NullEngine;
        config()->set('scout.prefix', 'app_');
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [
                'indexes' => ['deploys_replica'],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must include configured prefix [app_]');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testInfersEveryEffectiveModelIndex(): void
    {
        $engine = $this->algoliaEngine();
        ScoutConfigurationDistinctReadModel::$engine = $engine;
        config()->set('scout.prefix', 'app_');
        config()->set('scout.tenancy.models', [
            ScoutConfigurationDistinctReadModel::class => [
                'indexes' => ['app_archive'],
            ],
        ]);

        $configuration = $this->app->make(ScoutConfiguration::class);
        $entry = $configuration->validateModelSet($configuration->declaredModels())[ScoutConfigurationDistinctReadModel::class];

        $this->assertSame(['app_write', 'app_read', 'app_archive'], $entry['indexes']);
        $this->assertSame('app_write', $entry['write']);
    }

    public function testRejectsAdditionalIndexRepeatingInferredTarget(): void
    {
        ScoutConfigurationDistinctReadModel::$engine = new NullEngine;
        config()->set('scout.prefix', 'app_');
        config()->set('scout.tenancy.models', [
            ScoutConfigurationDistinctReadModel::class => [
                'indexes' => ['app_read'],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('repeats an index inferred');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testRejectsEmptyReadIndex(): void
    {
        ScoutConfigurationEmptyReadModel::$engine = new NullEngine;
        config()->set('scout.tenancy.models', [
            ScoutConfigurationEmptyReadModel::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(
            'must return a non-empty searchableAs() name',
        );

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    #[DataProvider('algoliaAndMeilisearchDrivers')]
    public function testRequiresDistinctExternalReadIndexToIncludeScoutPrefix(
        string $driver,
    ): void {
        ScoutConfigurationDistinctReadModel::$engine = $this->externalEngine(
            $driver,
        );
        config()->set('scout.prefix', 'tenant_');
        config()->set('scout.tenancy.models', [
            ScoutConfigurationDistinctReadModel::class => [],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('distinct searchableAs() targets');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testAcceptsUnprefixedDistinctReadIndexForTypesense(): void
    {
        $engine = $this->externalEngine('typesense');
        ScoutConfigurationDistinctReadModel::$engine = $engine;
        config()->set('scout.prefix', 'tenant_');
        config()->set('scout.tenancy.models', [
            ScoutConfigurationDistinctReadModel::class => [],
        ]);

        $configuration = $this->app->make(ScoutConfiguration::class);
        $entry = $configuration->validateModelSet($configuration->declaredModels())[ScoutConfigurationDistinctReadModel::class];

        $this->assertSame(['app_write', 'app_read'], $entry['indexes']);
    }

    #[DataProvider('algoliaAndMeilisearchDrivers')]
    public function testAcceptsEqualUnprefixedExternalReadAndWriteIndex(
        string $driver,
    ): void {
        $engine = $this->externalEngine($driver);
        ScoutConfigurationEqualUnprefixedModel::$engine = $engine;
        config()->set('scout.prefix', 'tenant_');
        config()->set('scout.tenancy.models', [
            ScoutConfigurationEqualUnprefixedModel::class => [],
        ]);

        $configuration = $this->app->make(ScoutConfiguration::class);
        $entry = $configuration->validateModelSet($configuration->declaredModels())[ScoutConfigurationEqualUnprefixedModel::class];

        $this->assertSame(['unprefixed_shared_index'], $entry['indexes']);
        $this->assertSame('unprefixed_shared_index', $entry['write']);
    }

    /**
     * Return drivers whose settings command prefixes raw index keys.
     */
    public static function algoliaAndMeilisearchDrivers(): array
    {
        return [
            ['algolia'],
            ['meilisearch'],
        ];
    }

    public function testRejectsDuplicateEffectiveIndexOwnersOnSameExternalEngine(): void
    {
        $engine = $this->algoliaEngine();
        ScoutConfigurationModel::$engine = $engine;
        ScoutConfigurationOtherModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [
                'indexes' => ['hypervel_shared_index'],
            ],
            ScoutConfigurationOtherModel::class => [
                'indexes' => ['hypervel_shared_index'],
            ],
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('is claimed by both');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testAllowsSameEffectiveIndexNameAcrossIndependentExternalEngines(): void
    {
        $firstEngine = $this->algoliaEngine();
        $secondEngine = $this->algoliaEngine();
        ScoutConfigurationModel::$engine = $firstEngine;
        ScoutConfigurationOtherModel::$engine = $secondEngine;
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [
                'indexes' => ['hypervel_shared_index'],
            ],
            ScoutConfigurationOtherModel::class => [
                'indexes' => ['hypervel_shared_index'],
            ],
        ]);

        $configuration = $this->app->make(ScoutConfiguration::class);
        $configuration->validate();

        $this->assertInstanceOf(
            ScoutConfigurationModel::class,
            $configuration->ownerOf('hypervel_shared_index', $firstEngine),
        );
        $this->assertInstanceOf(
            ScoutConfigurationOtherModel::class,
            $configuration->ownerOf('hypervel_shared_index', $secondEngine),
        );
    }

    #[Group('tenancy-security-invariant-search-tenant-filter')]
    public function testRejectsUnsupportedEngineFamilies(): void
    {
        ScoutConfigurationModel::$engine = Double::for(Engine::class)->strict();
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
        ]);

        $this->expectException(TenantScoutException::class);
        $this->expectExceptionMessage(PreparesPartitionedSearch::class);

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testTurbopufferSupportsSearchAndPurgeButRejectsCredentials(): void
    {
        ScoutConfigurationModel::$engine = new TurbopufferEngine(
            Double::for(TurbopufferClient::class)->strict(),
        );
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
        ]);

        $configuration = $this->app->make(ScoutConfiguration::class);
        $configuration->validate(requirePurgeCapability: true);

        config()->set('scout.tenancy.credentials.models', [
            ScoutConfigurationModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(IssuesScopedSearchKeys::class);

        $configuration->validate();
    }

    public function testPartitionedOnlyEngineRequiresDeletesByFilterForPurge(): void
    {
        ScoutConfigurationModel::$engine = Double::for(PartitionedEngine::class)->strict();
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
        ]);

        $configuration = $this->app->make(ScoutConfiguration::class);
        $configuration->validateConfigured();
        $configuration->validate(requirePurgeCapability: false);

        $this->expectException(TenantScoutException::class);
        $this->expectExceptionMessage(DeletesByFilter::class);

        $configuration->validate(requirePurgeCapability: true);
    }

    public function testRejectsUpdatesIndexSettingsEngineWithoutFilterAttributeCapability(): void
    {
        ScoutConfigurationModel::$engine = Double::for(PartitionedSettingsEngine::class)->strict();
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
        ]);

        $this->expectException(TenantScoutException::class);
        $this->expectExceptionMessage(ConfiguresFilterAttributes::class);

        $this->app->make(ScoutConfiguration::class)->validateConfigured();
    }

    public function testRejectsUndeclaredCredentialModels(): void
    {
        $engine = $this->algoliaEngine();
        ScoutConfigurationModel::$engine = $engine;
        ScoutConfigurationOtherModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
        ]);
        config()->set('scout.tenancy.credentials.models', [
            ScoutConfigurationOtherModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('conventional Models directory or declared');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testRejectsUndeclaredCredentialModelSharingDeclaredIndex(): void
    {
        ScoutConfigurationModel::$engine = $this->algoliaEngine();
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
        ]);
        config()->set('scout.tenancy.credentials.models', [
            ScoutConfigurationCollidingCredentialModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('conventional Models directory or declared');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testRejectsLocalCredentialEngine(): void
    {
        ScoutConfigurationModel::$engine = new NullEngine;
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
        ]);
        config()->set('scout.tenancy.credentials.models', [
            ScoutConfigurationModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage(IssuesScopedSearchKeys::class);

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testRejectsDistinctCredentialEngineInstancesEvenWithinSameClass(): void
    {
        ScoutConfigurationModel::$engine = $this->algoliaEngine();
        ScoutConfigurationOtherModel::$engine = $this->algoliaEngine();
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
            ScoutConfigurationOtherModel::class => [],
        ]);
        config()->set('scout.tenancy.credentials.models', [
            ScoutConfigurationModel::class,
            ScoutConfigurationOtherModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('one external engine');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testAcceptsSharedCredentialEngineInstanceAcrossModels(): void
    {
        $engine = $this->algoliaEngine();
        ScoutConfigurationModel::$engine = $engine;
        ScoutConfigurationOtherModel::$engine = $engine;
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
            ScoutConfigurationOtherModel::class => [],
        ]);
        config()->set('scout.tenancy.credentials.models', [
            ScoutConfigurationModel::class,
            ScoutConfigurationOtherModel::class,
        ]);

        $this->app->make(ScoutConfiguration::class)->validateConfigured();

        $this->assertSame(
            [ScoutConfigurationModel::class, ScoutConfigurationOtherModel::class],
            $this->app->make(ScoutConfiguration::class)->credentialModelClasses(),
        );
    }

    public function testRejectsMixedCredentialEngineFamilies(): void
    {
        ScoutConfigurationModel::$engine = $this->algoliaEngine();
        ScoutConfigurationOtherModel::$engine = new MeilisearchEngine(
            Double::for(MeilisearchClient::class)->strict(),
        );
        config()->set('scout.tenancy.models', [
            ScoutConfigurationModel::class => [],
            ScoutConfigurationOtherModel::class => [],
        ]);
        config()->set('scout.tenancy.credentials.models', [
            ScoutConfigurationModel::class,
            ScoutConfigurationOtherModel::class,
        ]);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('one external engine');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testRejectsNonPositiveCredentialTtl(): void
    {
        config()->set('scout.tenancy.credentials.ttl_seconds', 0);

        $this->expectException(MisconfigurationException::class);
        $this->expectExceptionMessage('must be a positive integer');

        $this->app->make(ScoutConfiguration::class)->validate();
    }

    public function testValidateConfiguredDoesNotWalkModelDirectories(): void
    {
        $discovery = Double::for(ModelDiscovery::class)->strict();
        $discovery->expects('discover')->never();
        $discovery->expects('isInConventionalDirectory')->never();

        $configuration = new ScoutConfiguration(
            $this->app->make('config'),
            $discovery,
        );

        $configuration->validateConfigured();
    }

    public function testDiscoversAndAdmitsConventionalAppAndEnabledModuleModels(): void
    {
        $files = $this->app->make('files');
        $appModelsDir = $this->app->path('Models');
        $appOtherDir = $this->app->path('ScoutDiscoveryOther');
        $modulesBase = $this->app->basePath('modules');
        $billingModuleDir = $modulesBase . '/ScoutDiscoveryBilling';
        $disabledModuleDir = $modulesBase . '/ScoutDiscoveryDisabled';

        $files->ensureDirectoryExists($appModelsDir);
        $files->ensureDirectoryExists($appOtherDir);
        $files->ensureDirectoryExists($billingModuleDir . '/src/Models');
        $files->ensureDirectoryExists($disabledModuleDir . '/src/Models');

        $appModelFile = $appModelsDir . '/ConventionalTenantItem.php';
        $appAbstractFile = $appModelsDir . '/AbstractConventionalTenantItem.php';
        $appUnscopedFile = $appModelsDir . '/ConventionalGlobalItem.php';
        $wrongDirFile = $appOtherDir . '/OutsideTenantItem.php';
        $enabledModuleFile = $billingModuleDir . '/src/Models/ModuleTenantInvoice.php';
        $disabledModuleFile = $disabledModuleDir . '/src/Models/DisabledModuleItem.php';

        $createdFiles = [
            $appModelFile,
            $appAbstractFile,
            $appUnscopedFile,
            $wrongDirFile,
            $enabledModuleFile,
            $disabledModuleFile,
        ];

        $sharedEngine = $this->algoliaEngine();

        try {
            file_put_contents($appModelFile, <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Models;
use Hypervel\Tests\Scout\Tenancy\ScoutConfigurationTest\ScoutDiscoveryModel;
class ConventionalTenantItem extends ScoutDiscoveryModel {}
class SneakyExtraModel extends ScoutDiscoveryModel {}
PHP);
            file_put_contents($appAbstractFile, <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Models;
use Hypervel\Tests\Scout\Tenancy\ScoutConfigurationTest\ScoutDiscoveryModel;
abstract class AbstractConventionalTenantItem extends ScoutDiscoveryModel {}
PHP);
            file_put_contents($appUnscopedFile, <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Models;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Scout\Searchable;
class ConventionalGlobalItem extends Model {
    use Searchable;
}
PHP);
            file_put_contents($wrongDirFile, <<<'PHP'
<?php
declare(strict_types=1);
namespace App\ScoutDiscoveryOther;
use Hypervel\Tests\Scout\Tenancy\ScoutConfigurationTest\ScoutDiscoveryModel;
class OutsideTenantItem extends ScoutDiscoveryModel {}
PHP);
            file_put_contents($enabledModuleFile, <<<'PHP'
<?php
declare(strict_types=1);
namespace Modules\ScoutDiscoveryBilling\Models;
use Hypervel\Tests\Scout\Tenancy\ScoutConfigurationTest\ScoutDiscoveryModel;
class ModuleTenantInvoice extends ScoutDiscoveryModel {}
PHP);
            file_put_contents($disabledModuleFile, <<<'PHP'
<?php
declare(strict_types=1);
namespace Modules\ScoutDiscoveryDisabled\Models;
use Hypervel\Tests\Scout\Tenancy\ScoutConfigurationTest\ScoutDiscoveryModel;
class DisabledModuleItem extends ScoutDiscoveryModel {}
PHP);

            foreach ($createdFiles as $file) {
                require_once $file;
            }

            $this->app->instance(ModuleRegistry::class, new ModuleRegistry(
                manifest: [
                    'acme/scout-discovery-billing' => [
                        'module' => [
                            'name' => 'scout_discovery_billing',
                            'install_path' => $billingModuleDir,
                            'namespaces' => ['Modules\ScoutDiscoveryBilling\\' => ['src']],
                            'requires' => [],
                            'dev_requires' => [],
                            'local' => true,
                        ],
                    ],
                    'acme/scout-discovery-disabled' => [
                        'module' => [
                            'name' => 'scout_discovery_disabled',
                            'install_path' => $disabledModuleDir,
                            'namespaces' => ['Modules\ScoutDiscoveryDisabled\\' => ['src']],
                            'requires' => [],
                            'dev_requires' => [],
                            'local' => true,
                        ],
                    ],
                ],
                vendorPath: $this->app->basePath('vendor'),
                disabled: ['scout_discovery_disabled'],
            ));
            $this->app->forgetInstance(ModelDiscovery::class);
            $this->app->forgetInstance(ScoutConfiguration::class);

            ScoutDiscoveryModel::$engine = $sharedEngine;

            $configuration = $this->app->make(ScoutConfiguration::class);

            $this->assertTrue($configuration->isModelAdmitted(\App\Models\ConventionalTenantItem::class));
            $this->assertTrue($configuration->isModelAdmitted(\Modules\ScoutDiscoveryBilling\Models\ModuleTenantInvoice::class));
            $this->assertFalse($configuration->isModelAdmitted(\App\Models\SneakyExtraModel::class));
            $this->assertFalse($configuration->isModelAdmitted(\App\Models\AbstractConventionalTenantItem::class));
            $this->assertFalse($configuration->isModelAdmitted(\App\ScoutDiscoveryOther\OutsideTenantItem::class));
            $this->assertFalse($configuration->isModelAdmitted(\Modules\ScoutDiscoveryDisabled\Models\DisabledModuleItem::class));

            config()->set('scout.tenancy.credentials.models', [
                \App\Models\ConventionalTenantItem::class,
                \Modules\ScoutDiscoveryBilling\Models\ModuleTenantInvoice::class,
            ]);
            $configuration->validateConfigured();

            // Credential issuance preserves configured order, excludes unexposed owners, and rejects collisions without walking directories.
            ScoutConfigurationModel::$engine = $sharedEngine;
            config()->set('scout.tenancy.models', [
                ScoutConfigurationModel::class => [],
                \App\Models\ConventionalTenantItem::class => [],
            ]);
            config()->set('scout.tenancy.credentials.models', [
                \Modules\ScoutDiscoveryBilling\Models\ModuleTenantInvoice::class,
                \App\Models\ConventionalTenantItem::class,
            ]);
            $this->assertSame(
                [
                    'hypervel_module_tenant_invoices',
                    'hypervel_conventional_tenant_items',
                ],
                $configuration->resolveCredentialTarget()['indexes'] ?? null,
            );

            config()->set('scout.tenancy.models', [
                ScoutConfigurationModel::class => [
                    'indexes' => ['hypervel_conventional_tenant_items'],
                ],
            ]);

            foreach ([
                static fn () => $configuration->validateConfigured(),
                static fn () => $configuration->resolveCredentialTarget(),
            ] as $check) {
                try {
                    $check();
                    $this->fail('Accepted a conventional credential model colliding with a declared owner.');
                } catch (MisconfigurationException $exception) {
                    $this->assertStringContainsString('is claimed by both', $exception->getMessage());
                }
            }

            config()->set('scout.tenancy.models', []);
            config()->set('scout.tenancy.credentials.models', []);

            $discovered = array_keys($configuration->models());
            $this->assertContains(\App\Models\ConventionalTenantItem::class, $discovered);
            $this->assertContains(\Modules\ScoutDiscoveryBilling\Models\ModuleTenantInvoice::class, $discovered);
            $this->assertNotContains(\App\Models\ConventionalGlobalItem::class, $discovered);
            $this->assertNotContains(\App\Models\AbstractConventionalTenantItem::class, $discovered);
            $this->assertNotContains(\App\Models\SneakyExtraModel::class, $discovered);
            $this->assertNotContains(\App\ScoutDiscoveryOther\OutsideTenantItem::class, $discovered);
            $this->assertNotContains(\Modules\ScoutDiscoveryDisabled\Models\DisabledModuleItem::class, $discovered);
        } finally {
            foreach ($createdFiles as $file) {
                $files->delete($file);
            }
            $files->deleteDirectory($appOtherDir);
            $files->deleteDirectory($billingModuleDir);
            $files->deleteDirectory($disabledModuleDir);
        }
    }

    /**
     * Create an Algolia engine without external I/O.
     */
    protected function algoliaEngine(): AlgoliaEngine
    {
        return new AlgoliaEngine(Double::for(SearchClient::class)->strict());
    }

    /**
     * Create a supported external engine without external I/O.
     */
    protected function externalEngine(string $driver): Engine
    {
        return match ($driver) {
            'algolia' => $this->algoliaEngine(),
            'meilisearch' => new MeilisearchEngine(
                Double::for(MeilisearchClient::class)->strict(),
            ),
            'typesense' => new TypesenseEngine(
                Double::for(TypesenseClient::class)->strict(),
                250,
            ),
        };
    }
}

class ScoutConfigurationModel extends Model
{
    use Searchable;
    use TenantScoped;

    public static ?Engine $engine = null;

    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }

    public function indexableAs(): string
    {
        return 'scout_configuration_models';
    }
}

class ScoutConfigurationOtherModel extends ScoutConfigurationModel
{
    public static ?Engine $engine = null;

    public function indexableAs(): string
    {
        return 'scout_configuration_other_models';
    }
}

class ScoutConfigurationDistinctReadModel extends ScoutConfigurationModel
{
    public static ?Engine $engine = null;

    public function indexableAs(): string
    {
        return 'app_write';
    }

    public function searchableAs(): string
    {
        return 'app_read';
    }
}

class ScoutConfigurationEmptyReadModel extends ScoutConfigurationModel
{
    public static ?Engine $engine = null;

    public function searchableAs(): string
    {
        return '';
    }
}

class ScoutConfigurationEqualUnprefixedModel extends Model
{
    use Searchable;
    use TenantScoped;

    public static ?Engine $engine = null;

    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }

    public function searchableAs(): string
    {
        return 'unprefixed_shared_index';
    }
}

class ScoutConfigurationCollidingCredentialModel extends ScoutConfigurationModel
{
}

abstract class ScoutConfigurationContractOnlyModel extends Model implements SearchableInterface
{
    public static function search(?string $query = '', ?Closure $callback = null): Builder
    {
        throw new LogicException('Model validation must not run a search.');
    }
}

abstract class ScoutConfigurationAbstractModel extends Model
{
    use Searchable;
    use TenantScoped;
}

class ScoutConfigurationUnscopedModel extends Model
{
    use Searchable;
}

abstract class ScoutDiscoveryModel extends Model
{
    use Searchable;
    use TenantScoped;

    public static ?Engine $engine = null;

    public function searchableUsing(): Engine
    {
        return static::$engine ?? new NullEngine;
    }
}
