<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Unit;

use App\Member;
use App\MemberWithCustomKey;
use App\MemberWithJsonCasts;
use App\MemberWithNonIncrementingStringKey;
use App\MemberWithoutTimestamps;
use App\UuidModel;
use Hypervel\Database\Migrations\Migration;
use Hypervel\Permission\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Permission\Models\Permission;
use Hypervel\Permission\Models\Role;
use Hypervel\Permission\PermissionRegistrar;
use Hypervel\PHPStan\Properties\ConnectionConfigResolver;
use Hypervel\PHPStan\Properties\MigrationCache;
use Hypervel\PHPStan\Properties\MigrationHelper;
use Hypervel\PHPStan\Properties\ModelCastHelper;
use Hypervel\PHPStan\Properties\ModelHelper;
use Hypervel\PHPStan\Properties\ModelPropertyHelper;
use Hypervel\PHPStan\Properties\Schema\DataTypeToPhpTypeConverter;
use Hypervel\PHPStan\Properties\SquashedMigrationHelper;
use Hypervel\PHPStan\Support\ConfigSourceResolver;
use Hypervel\PHPStan\Support\RuntimeInputs;
use Hypervel\Tests\PHPStan\Fixtures\OverridesConfig;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use ModelCastsParsing\UnknownCastsModel;
use ModelCastsParsing\VirtualCastModel;
use PDO;
use PHPStan\Analyser\DeclarationDependencyTracker;
use PHPStan\Analyser\FileAnalyser;
use PHPStan\Analyser\ResultCache\DirectoryResultCacheValueExtension;
use PHPStan\Analyser\ScopeFactory;
use PHPStan\Analyser\ValueDependencyCollector;
use PHPStan\Collectors\Registry as CollectorRegistry;
use PHPStan\File\FileHelper;
use PHPStan\Parser\Parser;
use PHPStan\PhpDoc\TypeStringResolver;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\DirectRegistry as DirectRuleRegistry;
use PHPStan\Testing\PHPStanTestCase;
use PHPStan\Type\NullType;
use PHPStan\Type\StringType;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use PHPUnit\Framework\Attributes\Test;
use SplFileInfo;

use function dirname;
use function Hypervel\Testbench\default_migration_path;
use function sys_get_temp_dir;

class ModelPropertyHelperTest extends PHPStanTestCase
{
    use OverridesConfig;
    use VerifiesDoubles;

    private ReflectionProvider $reflectionProvider;

    private Parser $parser;

    private FileHelper $fileHelper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reflectionProvider = $this->createReflectionProvider();
        $this->parser = self::getContainer()->getService('currentPhpVersionSimpleDirectParser');
        $this->fileHelper = self::getContainer()->getByType(FileHelper::class);
    }

    #[Test]
    public function itDoesNotTreatTheModelsOwnAttributeMethodsAsAccessors(): void
    {
        $helper = $this->buildModelPropertyHelper([]);
        $model = $this->reflectionProvider->getClass(Member::class);

        self::assertFalse($helper->hasAccessor($model, '_'));
        self::assertNull($helper->getGetMutatorType($model, '_'));
        self::assertSame('mixed', $helper->getAccessor($model, '_')->getWritableType()->describe(VerbosityLevel::typeOnly()));
    }

    #[Test]
    public function itUsesCustomTableNameWhenCheckingDatabaseProperty(): void
    {
        $modelPropertyHelper = $this->buildModelPropertyHelper(
            [__DIR__ . '/data/basic_migration'],
        );

        $classReflection = $this->reflectionProvider->getClass(Member::class);

        self::assertTrue($modelPropertyHelper->hasDatabaseProperty($classReflection, 'email')->yes());
        self::assertTrue($modelPropertyHelper->hasDatabaseProperty($classReflection, 'nonexistent_column')->no());
    }

    #[Test]
    public function itUsesCustomKeyMetadata(): void
    {
        $modelPropertyHelper = $this->buildModelPropertyHelper([__DIR__ . '/data/basic_migration']);
        $classReflection = $this->reflectionProvider->getClass(MemberWithCustomKey::class);

        self::assertTrue($modelPropertyHelper->hasDatabaseProperty($classReflection, 'uuid')->yes());
        self::assertInstanceOf(
            StringType::class,
            $modelPropertyHelper->getDatabaseProperty($classReflection, 'uuid')->getReadableType(),
        );
    }

    #[Test]
    public function itAppliesNonIncrementingStringKeyMetadata(): void
    {
        $modelPropertyHelper = $this->buildModelPropertyHelper([__DIR__ . '/data/basic_migration']);
        $classReflection = $this->reflectionProvider->getClass(MemberWithNonIncrementingStringKey::class);

        self::assertInstanceOf(
            StringType::class,
            $modelPropertyHelper->getDatabaseProperty($classReflection, 'id')->getReadableType(),
        );
    }

    #[Test]
    public function itInitializesTenantKeysWithoutConstructingPermissionModels(): void
    {
        PermissionRegistrar::useTenancyIntegration(Double::for(TenancyIntegration::class)->strict());

        try {
            foreach ([Role::class, Permission::class] as $class) {
                $model = ModelHelper::newInstanceWithoutConstructor($this->reflectionProvider->getClass($class));

                self::assertSame('string', $model->getKeyType());
                self::assertFalse($model->getIncrementing());
            }
        } finally {
            PermissionRegistrar::useTenancyIntegration(null);
        }
    }

    #[Test]
    public function itReadsTimestampsAsStringsWhenTimestampCastingIsDisabled(): void
    {
        $modelPropertyHelper = $this->buildModelPropertyHelper([__DIR__ . '/data/basic_migration']);
        $classReflection = $this->reflectionProvider->getClass(MemberWithoutTimestamps::class);

        self::assertTrue($modelPropertyHelper->hasDatabaseProperty($classReflection, 'created_at')->yes());
        self::assertInstanceOf(
            StringType::class,
            TypeCombinator::removeNull(
                $modelPropertyHelper->getDatabaseProperty($classReflection, 'created_at')->getReadableType(),
            ),
        );
    }

    /**
     * Attributes are named as the connection's ATTR_CASE fetches the columns, though the written name still names a column.
     */
    #[Test]
    public function itNamesAttributesAsTheConnectionFetchesColumns(): void
    {
        $this->withConfig(['database.connections.' . config('database.default') . '.options' => [PDO::ATTR_CASE => PDO::CASE_UPPER]], function (): void {
            $modelPropertyHelper = $this->buildModelPropertyHelper(
                [__DIR__ . '/data/basic_migration'],
                connectionConfigResolver: new ConnectionConfigResolver([]),
            );
            $member = $this->reflectionProvider->getClass(Member::class);

            self::assertTrue($modelPropertyHelper->hasDatabaseProperty($member, 'EMAIL')->yes());
            self::assertSame('string', $modelPropertyHelper->getDatabaseProperty($member, 'EMAIL')->getReadableType()->describe(VerbosityLevel::precise()));
            self::assertSame('null', $modelPropertyHelper->getDatabaseProperty($member, 'email')->getReadableType()->describe(VerbosityLevel::precise()));
        });
    }

    /**
     * A read can be null when a fetch option turns an empty string into null, even from a NOT NULL column,
     * and cannot be when a fetch option turns null into an empty string, except through a JSON cast,
     * which reads the empty string as null.
     */
    #[Test]
    public function itReadsNullAsTheConnectionsFetchOptionsProduceIt(): void
    {
        $cases = [
            PDO::NULL_NATURAL => ['Carbon\CarbonImmutable', 'mixed~null', 'mixed', 'array', 'array|null'],
            PDO::NULL_EMPTY_STRING => ['Carbon\CarbonImmutable|null', 'mixed', 'mixed', 'array|null', 'array|null'],
            PDO::NULL_TO_STRING => ['Carbon\CarbonImmutable', 'mixed~null', 'mixed~null', 'array', 'array|null'],
        ];

        foreach ($cases as $nulls => [$createdAt, $payload, $extra, $castPayload, $castExtra]) {
            // The cast's nullability follows the column the connection fetches, also under another name.
            foreach ([PDO::CASE_NATURAL => ['payload', 'extra'], PDO::CASE_UPPER => ['PAYLOAD', 'EXTRA']] as $case => [$payloadName, $extraName]) {
                $this->withConfig(['database.connections.' . config('database.default') . '.options' => [PDO::ATTR_ORACLE_NULLS => $nulls, PDO::ATTR_CASE => $case]], function () use ($castPayload, $castExtra, $payloadName, $extraName): void {
                    $modelPropertyHelper = $this->buildModelPropertyHelper(
                        [__DIR__ . '/data/fetch_options_migration'],
                        connectionConfigResolver: new ConnectionConfigResolver([]),
                    );
                    $member = $this->reflectionProvider->getClass(MemberWithJsonCasts::class);

                    self::assertSame($castPayload, $modelPropertyHelper->getDatabaseProperty($member, $payloadName)->getReadableType()->describe(VerbosityLevel::precise()));
                    self::assertSame($castExtra, $modelPropertyHelper->getDatabaseProperty($member, $extraName)->getReadableType()->describe(VerbosityLevel::precise()));
                });
            }

            $this->withConfig(['database.connections.' . config('database.default') . '.options' => [PDO::ATTR_ORACLE_NULLS => $nulls]], function () use ($createdAt, $payload, $extra): void {
                $modelPropertyHelper = $this->buildModelPropertyHelper(
                    [__DIR__ . '/data/fetch_options_migration'],
                    connectionConfigResolver: new ConnectionConfigResolver([]),
                );
                $member = $this->reflectionProvider->getClass(Member::class);

                self::assertSame($createdAt, $modelPropertyHelper->getDatabaseProperty($member, 'created_at')->getReadableType()->describe(VerbosityLevel::precise()));
                self::assertSame($payload, $modelPropertyHelper->getDatabaseProperty($member, 'payload')->getReadableType()->describe(VerbosityLevel::precise()));
                self::assertSame($extra, $modelPropertyHelper->getDatabaseProperty($member, 'extra')->getReadableType()->describe(VerbosityLevel::precise()));
                // Writes follow the column alone.
                self::assertFalse($modelPropertyHelper->getDatabaseProperty($member, 'created_at')->getWritableType()->accepts(new NullType, true)->yes());

                // A known type the driver's mapping does not cover reads as an unknown one.
                $connectionConfigResolver = new ConnectionConfigResolver([]);
                $dumpedPropertyHelper = $this->buildModelPropertyHelper(
                    [],
                    new MigrationHelper(
                        $this->parser,
                        [],
                        $this->fileHelper,
                        true,
                        $this->reflectionProvider,
                        self::getContainer()->getByType(InitializerExprTypeResolver::class),
                        $connectionConfigResolver,
                        self::getContainer(),
                    ),
                    [__DIR__ . '/data/schema/unmapped_type'],
                    $connectionConfigResolver,
                );
                self::assertSame($payload, $dumpedPropertyHelper->getDatabaseProperty($member, 'shape')->getReadableType()->describe(VerbosityLevel::precise()));
            });
        }
    }

    /**
     * The key type comes from the memoized instance, so it does not depend on whether casts were read first.
     */
    #[Test]
    public function itReadsAUniqueStringKeyBeforeAnyCasts(): void
    {
        $modelPropertyHelper = $this->buildModelPropertyHelper([]);

        self::assertSame(
            'string',
            $modelPropertyHelper->getDatabaseProperty($this->reflectionProvider->getClass(UuidModel::class), 'id')->getReadableType()->describe(VerbosityLevel::precise()),
        );
    }

    /**
     * Unlike upstream, which reported the columns of unknown tables as missing, a model whose schema is
     * not known has its properties assumed.
     */
    #[Test]
    public function itLoadsMigrationsOnlyOnceWhenNoTablesAreFound(): void
    {
        $migrationHelper = new class($this->parser, ['foobar'], $this->fileHelper, false, $this->reflectionProvider, self::getContainer()->getByType(InitializerExprTypeResolver::class), self::getContainer()->getByType(ConnectionConfigResolver::class), self::getContainer()) extends MigrationHelper {
            public int $migrationFileLookups = 0;

            /** @return SplFileInfo[] */
            public function getMigrationFiles(): array
            {
                ++$this->migrationFileLookups;

                return parent::getMigrationFiles();
            }
        };

        $modelPropertyHelper = $this->buildModelPropertyHelper([], $migrationHelper, ['foobar']);
        $member = $this->reflectionProvider->getClass(Member::class);

        self::assertTrue($modelPropertyHelper->hasDatabaseProperty($member, 'email')->maybe());
        $lookupsAfterFirstLoad = $migrationHelper->migrationFileLookups;

        // An empty result still counts as loaded, so later lookups must not scan again.
        self::assertTrue($modelPropertyHelper->hasDatabaseProperty($member, 'name')->maybe());
        self::assertTrue($modelPropertyHelper->hasDatabaseProperty($this->reflectionProvider->getClass(MemberWithCustomKey::class), 'title')->maybe());
        self::assertSame($lookupsAfterFirstLoad, $migrationHelper->migrationFileLookups);
    }

    /**
     * A cast key is an attribute without a column, but casts() that cannot be read do not make every name one.
     */
    #[Test]
    public function itTreatsCastKeysAsAttributes(): void
    {
        $modelPropertyHelper = self::getContainer()->getByType(ModelPropertyHelper::class);

        self::assertTrue($modelPropertyHelper->hasDatabaseProperty($this->reflectionProvider->getClass(VirtualCastModel::class), 'dimensions')->yes());
        self::assertTrue($modelPropertyHelper->hasDatabaseProperty($this->reflectionProvider->getClass(UnknownCastsModel::class), 'misspelled')->no());
    }

    #[Test]
    public function itLeavesTheSchemaUnknownWhenOnlyAMigrationStubIsVisible(): void
    {
        $member = $this->reflectionProvider->getClass(Member::class);
        $stubProvider = Double::for(ReflectionProvider::class)->strict();
        $stubProvider->expects('hasClass')->with(Migration::class)->returns(true);
        $stubProvider->expects('getClass')->with(Migration::class)->returns($member);
        $migrations = Double::for(MigrationHelper::class)->strict();
        $cache = Double::for(MigrationCache::class)->strict();

        $helper = $this->buildModelPropertyHelper([], $migrations, reflectionProvider: $stubProvider, migrationCache: $cache);

        $this->assertTrue($helper->hasDatabaseProperty($member, 'email')->maybe());
        $migrations->unused();
        $cache->unused();
    }

    #[Test]
    public function itTracksTheSchemaDirectoriesForFilesUsingAModel(): void
    {
        $container = self::getContainer();
        $collector = $container->getByType(ValueDependencyCollector::class);

        $expected = [];

        $paths = $container->getByType(MigrationHelper::class)->getMigrationPaths();
        self::assertArrayHasKey(default_migration_path(), $paths);
        self::assertArrayHasKey('workbench/database/migrations', $paths);

        foreach ($paths as $directory => $pattern) {
            self::assertSame('*_*.php', $pattern);
            $expected[] = ValueDependencyCollector::getId(DirectoryResultCacheValueExtension::class, $collector->getDirectoryKey($directory, $pattern));
        }

        foreach ($container->getByType(SquashedMigrationHelper::class)->getSchemaDirectories() as $directory) {
            $expected[] = ValueDependencyCollector::getId(DirectoryResultCacheValueExtension::class, $collector->getDirectoryKey($directory, '*'));
        }

        // App migrations and dumps, the provider path, both Testbench paths, and the three fixture modules.
        self::assertCount(8, $expected);

        $usingModel = $this->analyseValueDependencies(__DIR__ . '/data/model-schema-dependency.php');

        foreach ($expected as $id) {
            self::assertContains($id, $usingModel);
        }

        self::assertSame([], $this->analyseValueDependencies(__DIR__ . '/data/no-model-schema-dependency.php'));
    }

    /** @return list<string> the ids of the values the analysis of the file depends on */
    private function analyseValueDependencies(string $file): array
    {
        $file = $this->fileHelper->normalizePath($file);
        $result = self::getContainer()->getByType(FileAnalyser::class)->analyseFile(
            $file,
            [$file => true],
            new DirectRuleRegistry([]),
            new CollectorRegistry([]),
            null,
        );

        self::assertSame([], $result->getErrors());

        return $result->getValueDependencies()['dependents'][$file]['analysis'];
    }

    /**
     * @param string[] $migrationPaths
     * @param string[] $schemaPaths
     */
    private function buildModelPropertyHelper(
        array $migrationPaths,
        ?MigrationHelper $migrationHelper = null,
        array $schemaPaths = [],
        ?ConnectionConfigResolver $connectionConfigResolver = null,
        ?ReflectionProvider $reflectionProvider = null,
        ?MigrationCache $migrationCache = null,
    ): ModelPropertyHelper {
        $connectionConfigResolver ??= self::getContainer()->getByType(ConnectionConfigResolver::class);

        $migrationHelper ??= new MigrationHelper(
            $this->parser,
            $migrationPaths,
            $this->fileHelper,
            false,
            $this->reflectionProvider,
            self::getContainer()->getByType(InitializerExprTypeResolver::class),
            $connectionConfigResolver,
            self::getContainer(),
        );

        $squashedMigrationHelper = new SquashedMigrationHelper(
            $schemaPaths,
            $this->fileHelper,
            $connectionConfigResolver,
            false,
        );

        $modelHelper = self::getContainer()->getByType(ModelHelper::class);

        $modelCastHelper = new ModelCastHelper(
            $this->reflectionProvider,
            self::getContainer()->getService('cachedRichParser'),
            false,
            self::getContainer()->getByType(ScopeFactory::class),
            self::getContainer()->getByType(DeclarationDependencyTracker::class),
            $modelHelper,
        );

        return new ModelPropertyHelper(
            self::getContainer()->getByType(TypeStringResolver::class),
            $migrationHelper,
            $squashedMigrationHelper,
            $modelCastHelper,
            $modelHelper,
            $migrationCache ?? new MigrationCache($connectionConfigResolver, sys_get_temp_dir(), false),
            self::getContainer()->getByType(DeclarationDependencyTracker::class),
            $reflectionProvider ?? $this->reflectionProvider,
            $connectionConfigResolver,
            self::getContainer()->getByType(DataTypeToPhpTypeConverter::class),
            self::getContainer()->getByType(ConfigSourceResolver::class),
            self::getContainer()->getByType(RuntimeInputs::class),
        );
    }

    /** @return string[] */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__) . '/phpstan-tests.neon'];
    }
}
