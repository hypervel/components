<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Modules;

use Hypervel\Container\Container;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\PackageManifest;
use Hypervel\PHPStan\Properties\ConnectionConfigResolver;
use Hypervel\PHPStan\Properties\MigrationCache;
use Hypervel\PHPStan\Properties\ModelCastHelper;
use Hypervel\PHPStan\Properties\ModelHelper;
use Hypervel\PHPStan\Properties\ModelPropertyHelper;
use Hypervel\PHPStan\Properties\Schema\DataTypeToPhpTypeConverter;
use Hypervel\PHPStan\Properties\SquashedMigrationHelper;
use Hypervel\PHPStan\Rules\Modules\ModuleTableAccessRule;
use Hypervel\PHPStan\Support\ConfigSourceResolver;
use Hypervel\PHPStan\Support\ModuleMap;
use Hypervel\PHPStan\Support\RuntimeInputs;
use Hypervel\Support\Modules\Module;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\PHPStan\Fixtures\CreatesMigrationHelpers;
use Hypervel\Tests\PHPStan\Fixtures\OverridesConfig;
use Hypervel\Tests\PHPStan\Fixtures\RunsWithNeonOverride;
use PHPStan\Analyser\DeclarationDependencyTracker;
use PHPStan\File\FileHelper;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Symfony\Component\Filesystem\Path;

use function array_filter;
use function dirname;
use function file_put_contents;
use function mkdir;

/** @extends RuleTestCase<ModuleTableAccessRule> */
class ModuleTableAccessRuleTest extends RuleTestCase
{
    use CreatesMigrationHelpers;
    use OverridesConfig;
    use RunsWithNeonOverride;

    private ?ModuleTableAccessRule $customRule = null;

    protected function getRule(): Rule
    {
        return $this->customRule ?? self::getContainer()->getByType(ModuleTableAccessRule::class);
    }

    public function testReportsDirectQueriesAgainstModuleTablesAcrossAllSupportedMethods(): void
    {
        $error = static fn (string $module, string $table, int $line): array => [
            "Code outside module [{$module}] directly queries its table [{$table}].",
            $line,
            "Access this data through module [{$module}]'s public models or API instead.",
        ];

        $this->analyse([dirname(__DIR__, 2) . '/Fixtures/Rules/Modules/tables/AppQueriesModuleTables.php'], [
            $error('blog', 'blog_posts', 34),
            $error('blog', 'blog_posts', 35),
            $error('blog', 'blog_posts', 36),
            $error('billing', 'billing_invoices', 37),
            $error('reports', 'reports', 38),
            $error('blog', 'blog_posts', 39),
            $error('blog', 'blog_posts', 40),
            $error('blog', 'blog_posts', 41),
            $error('blog', 'blog_posts', 42),
            $error('blog', 'blog_posts', 43),
            $error('blog', 'blog_posts', 44),
            $error('blog', 'blog_posts', 45),
            $error('blog', 'blog_posts', 46),
            $error('blog', 'blog_posts', 47),
            $error('blog', 'blog_posts', 48),
            $error('billing', 'billing_invoices', 49),
            $error('reports', 'reports', 50),
            $error('blog', 'blog_posts', 51),
            $error('billing', 'billing_invoices', 52),
        ]);
    }

    public function testOwnModuleAppMigrationPrefixedConnectionAndModuleTests(): void
    {
        $tempDir = ParallelTesting::tempDir('PHPStanModuleTableAccess');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($tempDir);
        mkdir($tempDir . '/modules/alpha/database/migrations', 0777, true);
        mkdir($tempDir . '/modules/alpha/src', 0777, true);
        mkdir($tempDir . '/modules/beta/src', 0777, true);
        mkdir($tempDir . '/modules/beta/tests', 0777, true);
        mkdir($tempDir . '/database/migrations', 0777, true);

        file_put_contents($tempDir . '/modules/alpha/database/migrations/2024_01_01_000000_create_alpha_tables.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Database\Migrations\Migration;
            use Hypervel\Database\Schema\Blueprint;
            use Hypervel\Support\Facades\Schema;

            return new class extends Migration {
                public function up(): void
                {
                    Schema::create('alpha_items', function (Blueprint $table) {
                        $table->id();
                    });

                    Schema::connection('prefixed')->create('prefixed_items', function (Blueprint $table) {
                        $table->id();
                    });
                }
            };
            PHP);

        file_put_contents($tempDir . '/database/migrations/2024_01_01_000000_create_app_records_table.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Hypervel\Database\Migrations\Migration;
            use Hypervel\Database\Schema\Blueprint;
            use Hypervel\Support\Facades\Schema;

            return new class extends Migration {
                public function up(): void
                {
                    Schema::create('app_records', function (Blueprint $table) {
                        $table->id();
                    });
                }
            };
            PHP);

        $alphaFile = $tempDir . '/modules/alpha/src/OwnQueries.php';
        file_put_contents($alphaFile, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace TempAlpha;

            use Hypervel\Support\Facades\DB;

            class OwnQueries
            {
                public function run(): void
                {
                    DB::table('alpha_items');
                    DB::connection('prefixed')->table('prefixed_items');
                    DB::table('app_records');
                }
            }
            PHP);

        $betaFile = $tempDir . '/modules/beta/src/CrossModuleQueries.php';
        file_put_contents($betaFile, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace TempBeta;

            use Hypervel\Support\Facades\DB;

            class CrossModuleQueries
            {
                public function run(): void
                {
                    DB::table('alpha_items');
                    DB::connection('prefixed')->table('prefixed_items');
                    DB::table('app_records');
                }
            }
            PHP);

        $betaTestFile = $tempDir . '/modules/beta/tests/BetaTableTest.php';
        file_put_contents($betaTestFile, <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace TempBeta\Tests;

            use Hypervel\Support\Facades\DB;

            class BetaTableTest
            {
                public function run(): void
                {
                    DB::table('alpha_items');
                }
            }
            PHP);

        $vendorPath = dirname(__DIR__, 4) . '/vendor';
        $composerDir = $vendorPath . '/composer';

        $registry = new ModuleRegistry([
            'modules/alpha' => [
                'providers' => [],
                'version' => '1.0.0',
                'module' => PackageManifest::moduleMetadata([
                    'name' => 'modules/alpha',
                    'type' => Module::PACKAGE_TYPE,
                    'version' => '1.0.0',
                    'install-path' => Path::makeRelative($tempDir . '/modules/alpha', $composerDir),
                    'dist' => ['type' => 'path'],
                    'require' => [],
                    'autoload' => ['psr-4' => ['TempAlpha\\' => 'src/']],
                ]),
            ],
            'modules/beta' => [
                'providers' => [],
                'version' => '1.0.0',
                'module' => PackageManifest::moduleMetadata([
                    'name' => 'modules/beta',
                    'type' => Module::PACKAGE_TYPE,
                    'version' => '1.0.0',
                    'install-path' => Path::makeRelative($tempDir . '/modules/beta', $composerDir),
                    'dist' => ['type' => 'path'],
                    'require' => [],
                    'autoload' => ['psr-4' => ['TempBeta\\' => 'src/', 'TempBeta\Tests\\' => 'tests/']],
                ]),
            ],
        ], $vendorPath);

        $container = Container::getInstance();
        $previousRegistry = $container->make(ModuleRegistry::class);

        try {
            $container->instance(ModuleRegistry::class, $registry);

            $this->withConfig([
                'database.connections.prefixed' => [
                    'driver' => 'sqlite',
                    'database' => ':memory:',
                    'prefix' => 'pfx_',
                ],
            ], function () use ($tempDir, $alphaFile, $betaFile, $betaTestFile): void {
                $phpstanContainer = self::getContainer();
                $resolver = new ConnectionConfigResolver([]);
                $migrationHelper = $this->createMigrationHelper(
                    paths: [$tempDir . '/modules/alpha/database/migrations', $tempDir . '/database/migrations'],
                    resolver: $resolver,
                );
                $squashedHelper = new SquashedMigrationHelper(
                    [],
                    $phpstanContainer->getByType(FileHelper::class),
                    $resolver,
                    true,
                );
                $modelPropertyHelper = new ModelPropertyHelper(
                    $phpstanContainer->getByType(TypeStringResolver::class),
                    $migrationHelper,
                    $squashedHelper,
                    $phpstanContainer->getByType(ModelCastHelper::class),
                    $phpstanContainer->getByType(ModelHelper::class),
                    new MigrationCache($resolver, $tempDir . '/migration-cache', false),
                    $phpstanContainer->getByType(DeclarationDependencyTracker::class),
                    $phpstanContainer->getByType(ReflectionProvider::class),
                    $resolver,
                    $phpstanContainer->getByType(DataTypeToPhpTypeConverter::class),
                    $phpstanContainer->getByType(ConfigSourceResolver::class),
                    $phpstanContainer->getByType(RuntimeInputs::class),
                );

                $this->customRule = new ModuleTableAccessRule(
                    $phpstanContainer->getByType(ModuleMap::class),
                    $modelPropertyHelper,
                    $phpstanContainer->getByType(RuntimeInputs::class),
                );

                $this->analyse([$alphaFile], []);
                $this->analyse([$betaTestFile], []);
                $this->analyse([$betaFile], [
                    [
                        'Module [beta] directly queries table [alpha_items], which belongs to module [alpha].',
                        13,
                        "Access this data through module [alpha]'s public models or API instead.",
                    ],
                    [
                        'Module [beta] directly queries table [prefixed_items], which belongs to module [alpha].',
                        14,
                        "Access this data through module [alpha]'s public models or API instead.",
                    ],
                ]);
            });
        } finally {
            $this->customRule = null;
            $container->instance(ModuleRegistry::class, $previousRegistry);
            $filesystem->deleteDirectory($tempDir);
        }
    }

    public function testCheckCanBeDisabledByParameter(): void
    {
        $tempDir = ParallelTesting::tempDir('PHPStanModuleTableAccessDisabled');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($tempDir);

        try {
            $errors = $this->analyseWithNeonOverride(
                dirname(__DIR__, 2) . '/Fixtures/Rules/Modules/tables/AppQueriesModuleTables.php',
                "parameters:\n    checkModuleTables: false\n",
                $tempDir,
            );
            $tableErrors = array_filter(
                $errors,
                static fn ($error): bool => $error->getIdentifier() === 'hypervel.module.tableAccess',
            );

            $this->assertSame([], $tableErrors);
        } finally {
            $filesystem->deleteDirectory($tempDir);
        }
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__) . '/phpstan-rules.neon'];
    }
}
