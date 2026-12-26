<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Unit;

use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Concerns\HasUniqueStringIds;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\NestedSet\NestedSet;
use Hypervel\Passport\Enums\KeyStore;
use Hypervel\Pennant\FeatureManager;
use Hypervel\Pennant\Integrations\Tenancy\TenancyIntegration as PennantTenancyIntegration;
use Hypervel\PHPStan\Properties\ConnectionConfigResolver;
use Hypervel\PHPStan\Properties\SchemaAggregator;
use Hypervel\PHPStan\Properties\SchemaConnection;
use Hypervel\PHPStan\Properties\SchemaTable;
use Hypervel\PHPStan\Schema\BlueprintMacroExtension;
use Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar;
use Hypervel\Tenancy\Database\Schema\TenancyBlueprints;
use Hypervel\Tenancy\PHPStan\TenancyBlueprintMacros;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Tests\Database\Fixtures\Models\EloquentModelUsingIntegerKeyType;
use Hypervel\Tests\PHPStan\Fixtures\Bootstrap\Billing\BillingBlueprintMacros;
use Hypervel\Tests\PHPStan\Fixtures\Bootstrap\Billing\BillingSchema;
use Hypervel\Tests\PHPStan\Fixtures\CreatesMigrationHelpers;
use Hypervel\Tests\PHPStan\Fixtures\OverridesConfig;
use Hypervel\Tests\PHPStan\Fixtures\ReadsSchemaFacts;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\Author;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\BillingConfiguration;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\ChainBlueprintMacros;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\ConnectionPropertyMigration;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\Constants;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\InheritedConstants;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\KeyedByUuid;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\Person;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\SentinelMigration;
use Hypervel\Tests\PHPStan\Fixtures\SchemaAggregator\TypedConstants;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPStan\DependencyInjection\Container as PHPStanContainer;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\InitializerExprTypeResolver;
use PHPStan\Testing\PHPStanTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionProperty;

use function array_key_exists;
use function array_keys;
use function array_map;
use function dirname;
use function in_array;
use function sprintf;
use function str_replace;

class SchemaAggregatorTest extends PHPStanTestCase
{
    use CreatesMigrationHelpers;
    use OverridesConfig;
    use ReadsSchemaFacts;
    use VerifiesDoubles;

    #[Test]
    #[DataProvider('tableConstants')]
    public function itResolvesTableConstantInitializers(string $constant): void
    {
        $aggregator = $this->aggregate(<<<PHP
            Schema::create({$constant}, function (Blueprint \$table) {
                \$table->id();
            });

            Schema::table({$constant}, function (Blueprint \$table) {
                \$table->string('email')->nullable();
            });
        PHP);

        $this->assertSame([
            'id' => ['int<0, max>|numeric-string', false],
            'email' => ['string', true],
        ], $this->columns($aggregator, 'users'));
    }

    /** @return iterable<string, array{string}> */
    public static function tableConstants(): iterable
    {
        yield 'untyped' => ['Constants::USERS'];
        yield 'PHPDoc type' => ['Constants::DOCUMENTED_USERS'];
        yield 'inherited initializer' => ['InheritedConstants::DOCUMENTED_USERS'];
        yield 'native type' => ['TypedConstants::USERS'];
        yield 'typed expression' => ['TypedConstants::CONCATENATED_USERS'];
    }

    #[Test]
    public function itAppliesCreateTableSqlFromStatementCalls(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            DB::statement('CREATE TABLE `users` (
                `id` int unsigned NOT NULL,
                `email` varchar(255) DEFAULT NULL
            )');

            Schema::table('users', function (Blueprint $table) {
                $table->string('name');
            });

            DB::connection('mysql')->statement('CREATE TABLE `reports` (`id` int unsigned NOT NULL)');

            \Hypervel\Support\Facades\DB::unprepared(<<<'SQL'
                CREATE TABLE `posts` (`id` int NOT NULL);
                CREATE TABLE `comments` (`id` int NOT NULL, `body` varchar(255) NULL);
            SQL);
        PHP);

        $this->assertSame([
            'id' => ['int<0, max>', false],
            'email' => ['string', true],
            'name' => ['string', false],
        ], $this->columns($aggregator, 'users'));
        $this->assertSame(['id' => ['int<0, max>', false]], $this->columns($aggregator, 'reports'));
        $this->assertSame(['id' => ['int', false]], $this->columns($aggregator, 'posts'));
        $this->assertSame(['id' => ['int', false], 'body' => ['string', true]], $this->columns($aggregator, 'comments'));
        $this->assertTrue($this->table($aggregator, 'comments')->complete);
    }

    /**
     * Unlike upstream, which kept the Blueprint columns, statements that change a known relation make it unknown.
     */
    #[Test]
    public function itForgetsRelationsRawSqlChanges(): void
    {
        foreach ([
            'DB facade' => ['', 'DB::statement'],
            'Schema facade connection' => ['', 'Schema::getConnection()->statement'],
            'schema builder connection' => ["\$schema = Schema::connection('mysql');", '$schema->getConnection()->statement'],
        ] as $case => [$setup, $statement]) {
            $aggregator = $this->aggregate(<<<PHP
                Schema::create('users', function (Blueprint \$table) {
                    \$table->string('name');
                });

                Schema::create('posts', function (Blueprint \$table) {
                    \$table->string('title');
                });

                {$setup}
                {$statement}('ALTER TABLE users RENAME COLUMN name TO full_name');
                {$statement}('INSERT INTO posts (title) VALUES (1)');
            PHP);

            $this->assertSame([], $this->columns($aggregator, 'users'), $case);
            $this->assertFalse($this->table($aggregator, 'users')->complete, $case);
            $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts'), $case);
            $this->assertTrue($this->table($aggregator, 'posts')->complete, $case);
            $this->assertTrue($this->schema($aggregator)->complete, $case);
        }
    }

    #[Test]
    #[DataProvider('unreadableSql')]
    public function itForgetsTheConnectionUnreadableSqlRunsOn(string $statement): void
    {
        $aggregator = $this->aggregate(<<<PHP
            Schema::create('users', function (Blueprint \$table) {
                \$table->string('name');
            });

            {$statement}
        PHP);

        $this->assertNull($this->columns($aggregator, 'users'));
        $this->assertFalse($this->schema($aggregator)->complete);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableSql(): iterable
    {
        yield 'rejected by the parser' => ["DB::statement('CREATE TABLE `broken (id INT)');"];
        yield 'not a literal' => ["\$sql = 'CREATE TABLE `skipped` (`id` int NOT NULL)';\nDB::statement(\$sql);"];
    }

    #[Test]
    #[DataProvider('indexMethodCalls')]
    public function itKeepsColumnsUnchangedByIndexMethods(string $indexMethodCall): void
    {
        $aggregator = $this->aggregate(<<<PHP
            Schema::create('posts', function (Blueprint \$table) {
                \$table->id();
                \$table->string('body')->nullable();
                \$table->geometry('location', 'point')->nullable();
                \$table->vector('embedding', 3)->nullable();
            });

            Schema::table('posts', function (Blueprint \$table) {
                {$indexMethodCall}
            });
        PHP);

        $this->assertSame([
            'id' => ['int<0, max>|numeric-string', false],
            'body' => ['string', true],
            'location' => [null, true],
            'embedding' => [null, true],
        ], $this->columns($aggregator, 'posts'));
        $this->assertTrue($this->table($aggregator, 'posts')->complete);
    }

    /** @return iterable<string, array{string}> */
    public static function indexMethodCalls(): iterable
    {
        yield 'fullText' => ["\$table->fullText('body');"];
        yield 'dropFullText' => ["\$table->dropFullText('posts_body_fulltext');"];
        yield 'spatialIndex' => ["\$table->spatialIndex('location');"];
        yield 'dropSpatialIndex' => ["\$table->dropSpatialIndex('posts_location_spatialindex');"];
        yield 'vectorIndex' => ["\$table->vectorIndex('embedding');"];
        yield 'rawIndex' => ["\$table->rawIndex('lower(body)', 'posts_body_lower_index');"];
    }

    /**
     * The engine, charset and collation properties choose table options, so setting them changes no column.
     */
    #[Test]
    public function itKeepsColumnsUnchangedByTableOptionProperties(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';
                $table->string('name');
            });
        PHP);

        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'users'));
        $this->assertTrue($this->table($aggregator, 'users')->complete);
    }

    #[Test]
    public function itReadsTheNullabilityOfTimeZoneYearAndSoftDeleteColumns(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('events', function (Blueprint $table) {
                $table->timestampTz('starts_at');
                $table->timeTz('opens_at');
                $table->year('founded_in');
                $table->timestampTz('published_at')->nullable();
                $table->softDeletesDatetime();
            });
        PHP);

        $this->assertSame([
            'starts_at' => ['string', false],
            'opens_at' => ['string', false],
            'founded_in' => ['int', false],
            'published_at' => ['string', true],
            'deleted_at' => ['string', true],
        ], $this->columns($aggregator, 'events'));
    }

    #[Test]
    public function itReadsTheColumnsOfDatetimes(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('events', function (Blueprint $table) {
                $table->datetimes();
            });
        PHP);

        $this->assertSame([
            'created_at' => ['string', true],
            'updated_at' => ['string', true],
        ], $this->columns($aggregator, 'events'));
    }

    #[Test]
    public function itResolvesColumnNameConstants(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('compensations', function (Blueprint $table) {
                $table->id();
                $table->decimal(Constants::AMOUNT, 10, 2)->nullable();
                $table->string(Constants::MISSING);
            });
        PHP);

        // An added column with an unknown name keeps the known columns.
        $this->assertSame([
            'id' => ['int<0, max>|numeric-string', false],
            'amount' => ['numeric-string', true],
        ], $this->columns($aggregator, 'compensations'));
        $this->assertFalse($this->table($aggregator, 'compensations')->complete);

        $aggregator = $this->aggregate(<<<'PHP'
            Schema::table('compensations', function (Blueprint $table) {
                $table->string(Constants::MISSING)->change();
            });
        PHP, aggregator: $aggregator);

        // change() may modify any known column.
        $this->assertSame([], $this->columns($aggregator, 'compensations'));
    }

    #[Test]
    public function itResolvesForeignIdsForTheIntegerKeyTypeAlias(): void
    {
        $model = EloquentModelUsingIntegerKeyType::class;
        $aggregator = $this->aggregate(<<<PHP
            Schema::create('posts', function (Blueprint \$table) {
                \$table->foreignIdFor('{$model}');
            });
        PHP);

        $this->assertSame([
            'model_using_integer_key_type_id' => ['int<0, max>|numeric-string', false],
        ], $this->columns($aggregator, 'posts'));
    }

    /**
     * The files a table's columns are read from are its sources, while the files that can change which tables exist
     * or which connection a migration runs on are sources of every fact.
     */
    #[Test]
    public function itRecordsTheFilesFactsAreReadFrom(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create(InheritedConstants::DOCUMENTED_USERS, function (Blueprint $table) {
                $table->decimal(Constants::AMOUNT, 10, 2);
                $table->foreignIdFor(Author::class);
            });
        PHP);

        // The nested trait makes the key a UUID.
        $this->assertSame([
            'amount' => ['numeric-string', false],
            'author_id' => ['string', false],
        ], $this->columns($aggregator, 'users'));
        // The model's sources include the constant its table property reads.
        $this->assertEqualsCanonicalizing(
            $this->fileNames(Constants::class, Author::class, Person::class, KeyedByUuid::class, HasUuids::class, HasUniqueStringIds::class, TypedConstants::class),
            array_keys($this->table($aggregator, 'users')->sources),
        );
        // A constant read through a subclass changes when the subclass overrides it.
        $this->assertEqualsCanonicalizing($this->fileNames(InheritedConstants::class, Constants::class), array_keys($aggregator->sources));

        $aggregator = $this->apply(<<<'PHP'
            return new class extends ConnectionPropertyMigration
            {
                public function up(): void
                {
                }
            };
        PHP);

        $this->assertSame($this->fileNames(ConnectionPropertyMigration::class), array_keys($aggregator->sources));
    }

    #[Test]
    public function itReadsColumnsFromMorphMethods(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('attachments', function (Blueprint $table) {
                $table->numericMorphs('numeric');
                $table->nullableNumericMorphs('nullable_numeric');
                $table->uuidMorphs('uuid');
                $table->nullableUuidMorphs('nullable_uuid');
                $table->ulidMorphs('ulid');
                $table->nullableUlidMorphs('nullable_ulid');
            });
        PHP);

        $this->assertSame([
            'numeric_type' => ['string', false],
            'numeric_id' => ['int<0, max>|numeric-string', false],
            'nullable_numeric_type' => ['string', true],
            'nullable_numeric_id' => ['int<0, max>|numeric-string', true],
            'uuid_type' => ['string', false],
            'uuid_id' => ['string', false],
            'nullable_uuid_type' => ['string', true],
            'nullable_uuid_id' => ['string', true],
            'ulid_type' => ['string', false],
            'ulid_id' => ['string', false],
            'nullable_ulid_type' => ['string', true],
            'nullable_ulid_id' => ['string', true],
        ], $this->columns($aggregator, 'attachments'));
    }

    #[Test]
    public function itReadsColumnsFromForeignIdForMethods(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('countries', function (Blueprint $table) {
                $table->string('code', 2)->primary();
            });

            Schema::create('cities', function (Blueprint $table) {
                $table->foreignIdFor(Country::class);
                $table->foreignUuidFor(\App\UuidModel::class);
                $table->foreignUlidFor(\App\UlidModel::class, 'custom_foreign_ulid_for_name')->nullable();
            });
        PHP);

        $this->assertSame([
            'country_code' => ['string', false],
            'uuid_model_id' => ['string', false],
            'custom_foreign_ulid_for_name' => ['string', true],
        ], $this->columns($aggregator, 'cities'));
    }

    /**
     * Unlike upstream, which guessed an integer column named after the class, the model's key name and type are unknown.
     */
    #[Test]
    public function itReadsForeignIdForColumnsOfUnknownModels(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('cities', function (Blueprint $table) {
                $table->foreignIdFor(MissingModel::class);
            });
        PHP);

        $this->assertSame([], $this->columns($aggregator, 'cities'));
        $this->assertFalse($this->table($aggregator, 'cities')->complete);
    }

    #[Test]
    public function itReadsTheColumnsOfNestedSetMacros(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('categories', function (Blueprint $table) {
                $table->string('name');
                $table->nestedSet();
            });

            Schema::create('integer_categories', fn (Blueprint $table) => $table->integerNestedSet());
            Schema::create('uuid_categories', fn (Blueprint $table) => $table->uuidNestedSet(['tenant_id']));
            Schema::create('ulid_categories', fn (Blueprint $table) => $table->ulidNestedSet());

            Schema::create('flat_categories', function (Blueprint $table) {
                $table->string('name');
                $table->nestedSet();
            });

            Schema::table('flat_categories', fn (Blueprint $table) => $table->dropNestedSet());
        PHP);

        $bounds = ['_lft' => ['int<0, max>', false], '_rgt' => ['int<0, max>', false], 'depth' => ['int<0, max>', false]];

        $this->assertSame(['name' => ['string', false]] + $bounds + ['parent_id' => ['int<0, max>|numeric-string', true]], $this->columns($aggregator, 'categories'));
        $this->assertSame($bounds + ['parent_id' => ['int<0, max>', true]], $this->columns($aggregator, 'integer_categories'));
        $this->assertSame($bounds + ['parent_id' => ['string', true]], $this->columns($aggregator, 'uuid_categories'));
        $this->assertSame($bounds + ['parent_id' => ['string', true]], $this->columns($aggregator, 'ulid_categories'));
        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'flat_categories'));
        $this->assertTrue($this->table($aggregator, 'flat_categories')->complete);
        [$source] = $this->fileNames(NestedSet::class);
        $this->assertArrayHasKey($source, $this->table($aggregator, 'categories')->sources);
    }

    #[Test]
    public function itReadsTheVectorColumnsOfScoutSearchableMacros(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('posts', function (Blueprint $table) {
                $table->string('title');
                $table->searchable(['title']);
                $table->searchable(['title'], tsvector: 'title_vector');
                $table->searchable(...[['title']], tsvector: 'body_vector');
            });

            Schema::table('posts', fn (Blueprint $table) => $table->dropSearchable(tsvector: 'title_vector'));
            Schema::table('posts', fn (Blueprint $table) => $table->dropSearchable());
        PHP, 'pgsql');

        $this->assertSame(['title' => ['string', false], 'body_vector' => ['string', false]], $this->columns($aggregator, 'posts', 'pgsql'));
        $this->assertTrue($this->table($aggregator, 'posts', 'pgsql')->complete);

        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('posts', function (Blueprint $table) {
                $table->string('title');
                $table->searchable(['title'], tsvector: $this->column);
            });
        PHP, 'pgsql', members: 'public string $column = "search_vector";');

        $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts', 'pgsql'));
        $this->assertFalse($this->table($aggregator, 'posts', 'pgsql')->complete);
    }

    #[Test]
    public function itForgetsTablesAnotherSearchableMacroChanges(): void
    {
        $macro = (new ReflectionProperty(Blueprint::class, 'macros'))->getValue()['searchable'];

        Blueprint::macro('searchable', function (): void {});

        try {
            $aggregator = $this->aggregate(<<<'PHP'
                Schema::create('posts', function (Blueprint $table) {
                    $table->string('title');
                    $table->searchable(['title']);
                });
            PHP, 'pgsql');
        } finally {
            Blueprint::macro('searchable', $macro);
        }

        $this->assertSame([], $this->columns($aggregator, 'posts', 'pgsql'));
        $this->assertFalse($this->table($aggregator, 'posts', 'pgsql')->complete);
    }

    #[Test]
    public function itReadsBillingMacrosInBlueprintOrder(): void
    {
        $property = new ReflectionProperty(Blueprint::class, 'macros');
        $original = $property->getValue();

        try {
            BillingSchema::register();
            $aggregator = $this->aggregate(<<<'PHP'
                Schema::create('invoices', function (Blueprint $table) {
                    $table->invoiceReference()->comment('external key');
                    $table->billingCustomer()->cascadeOnDelete();
                    $table->string('currency')->nullable();
                    $table->currencyAmount(column: 'net');
                    $table->currencyAmount('gross');
                });
                Schema::create('history', fn (Blueprint $table) => $table->currencyAmount('total'));
                Schema::table('history', fn (Blueprint $table) => $table->billingCustomer());
                Schema::create('adjustments', function (Blueprint $table) {
                    $table->invoiceReference();
                    $table->string($name);
                    $table->currencyAmount($name);
                });
                Schema::create('aliased', fn (Blueprint $table) => $table->currencyAmount('currency'));
                Schema::create('credits', function (Blueprint $table) {
                    if ($unknown) {
                        $table->string('currency');
                    }
                    $table->currencyAmount('amount');
                });
                PHP);
        } finally {
            $property->setValue(null, $original);
        }

        $this->assertSame([
            'invoice_reference' => ['string', false],
            'billing_customer_id' => ['string', false],
            'currency' => ['string', true],
            'net' => ['numeric-string', false],
            'gross' => ['numeric-string', false],
        ], $this->columns($aggregator, 'invoices'));
        $this->assertSame(['string', true], $this->columns($aggregator, 'history')['billing_customer_id']);
        $this->assertSame(['string', false], $this->columns($aggregator, 'history')['currency']);
        $this->assertSame(['currency' => ['numeric-string', false]], $this->columns($aggregator, 'aliased'));
        $this->assertSame(['invoice_reference' => ['string', false]], $this->columns($aggregator, 'adjustments'));
        $this->assertFalse($this->table($aggregator, 'adjustments')->complete);
        $this->assertSame([null, true], $this->columns($aggregator, 'credits')['currency']);
        [$source] = $this->fileNames(BillingBlueprintMacros::class);
        $this->assertArrayHasKey($source, $this->table($aggregator, 'invoices')->sources);
        $this->assertArrayNotHasKey($source, $aggregator->sources);
        $this->aggregate(<<<'PHP'
            Schema::table('history', function (Blueprint $table) {
                $table->dropColumn('currency');
                $table->currencyAmount('adjustment');
            });
            PHP, aggregator: $aggregator);
        $this->assertArrayNotHasKey('currency', $this->columns($aggregator, 'history'));
    }

    #[Test]
    public function itOnlyAppliesInvokedLinksAfterDescribedMacros(): void
    {
        $property = new ReflectionProperty(Blueprint::class, 'macros');
        $original = $property->getValue();

        try {
            ChainBlueprintMacros::register();
            foreach ([
                'sameBlueprint()->string("extra")' => false,
                'sameBlueprint()->string(...)' => true,
                'firstColumn()->nullable()' => false,
                'firstColumn()->name("renamed")' => false,
                'firstColumn()->when(true, fn ($column) => $column->nullable())' => false,
                'firstColumn()->comment("key")' => true,
            ] as $chain => $complete) {
                $aggregator = $this->aggregate(<<<PHP
                    Schema::create('posts', function (Blueprint \$table) {
                        \$table->string('title');
                        \$table->string('dropped');
                        \$table->dropColumn('dropped');
                        \$table->{$chain};
                    });
                    PHP);

                $this->assertSame($complete, $this->table($aggregator, 'posts')->complete, $chain);
                $this->assertSame($complete ? ['title' => ['string', false]] : [], $this->columns($aggregator, 'posts'), $chain);
            }
        } finally {
            $property->setValue(null, $original);
        }
    }

    /**
     * Unlike upstream, which skipped the calls, names that are not strings make what they change unknown.
     */
    #[Test]
    #[DataProvider('enumCases')]
    public function itForgetsWhatEnumCaseNamesChange(string $case): void
    {
        $aggregator = $this->aggregate(<<<PHP
            Schema::create('statuses', function (Blueprint \$table) {
                \$table->id();
                \$table->string({$case});
            });
        PHP);

        $this->assertSame(['id' => ['int<0, max>|numeric-string', false]], $this->columns($aggregator, 'statuses'));
        $this->assertFalse($this->table($aggregator, 'statuses')->complete);

        $aggregator = $this->aggregate(<<<PHP
            Schema::create({$case}, function (Blueprint \$table) {
                \$table->id();
            });
        PHP, aggregator: $aggregator);

        $this->assertFalse($this->schema($aggregator)->complete);
    }

    /** @return iterable<string, array{string}> */
    public static function enumCases(): iterable
    {
        yield 'pure' => ['PureStatus::Draft'];
        yield 'backed' => ['BackedStatus::Draft'];
    }

    #[Test]
    public function itReadsArrowFunctionMigrationCallbacks(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->id());

            Schema::table('users', fn (Blueprint $table) => $table->string('kyc_status')->nullable());

            Schema::table('users', function (Blueprint $table) {
                $table->after('id', fn (Blueprint $table) => $table->integer('age'));
            });
        PHP);

        $this->assertSame([
            'id' => ['int<0, max>|numeric-string', false],
            'kyc_status' => ['string', true],
            'age' => ['int', false],
        ], $this->columns($aggregator, 'users'));
    }

    /**
     * Unlike upstream, which skipped them, callbacks the aggregator cannot follow make their table unknown.
     */
    #[Test]
    public function itForgetsTablesUnfollowableCallbacksChange(): void
    {
        foreach ([
            "Schema::table('users', fn (NotABlueprint \$table) => \$table->string('name'));",
            "Schema::table('users', fn () => null);",
            "Schema::table('users', function (Blueprint \$table) {\n    \$table->after('id', fn () => null);\n});",
            "Schema::table('users', \$callback);",
        ] as $statement) {
            $aggregator = $this->aggregate(<<<PHP
                Schema::create('users', fn (Blueprint \$table) => \$table->id());

                Schema::create('posts', fn (Blueprint \$table) => \$table->id());

                {$statement}
            PHP);

            $this->assertSame([], $this->columns($aggregator, 'users'), $statement);
            $this->assertFalse($this->table($aggregator, 'users')->complete, $statement);
            $this->assertSame(['id' => ['int<0, max>|numeric-string', false]], $this->columns($aggregator, 'posts'), $statement);
        }
    }

    #[Test]
    public function itLeavesNoMissingColumnClaimAfterRawDropsAndRenames(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));
            Schema::create('posts', fn (Blueprint $table) => $table->string('title'));
            Schema::create('tags', fn (Blueprint $table) => $table->string('label'));

            DB::statement('DROP TABLE users');
            DB::statement('ALTER TABLE posts RENAME TO articles');
            DB::statement('CREATE INDEX tags_label_index ON tags (label)');
        PHP);

        foreach (['users', 'posts', 'articles'] as $table) {
            $this->assertSame([], $this->columns($aggregator, $table), $table);
            $this->assertFalse($this->table($aggregator, $table)->complete, $table);
        }

        // Index statements keep the facts.
        $this->assertSame(['label' => ['string', false]], $this->columns($aggregator, 'tags'));
        $this->assertTrue($this->table($aggregator, 'tags')->complete);

        // A table the same input creates and alters is unknown, so an alteration the parser could not apply leaves no column behind.
        $aggregator = $this->aggregate("DB::statement('CREATE TABLE users (id INTEGER, name TEXT); ALTER TABLE users DROP COLUMN name;');", 'sqlite');

        $this->assertSame([], $this->columns($aggregator, 'users', 'sqlite'));
        $this->assertFalse($this->table($aggregator, 'users', 'sqlite')->complete);
    }

    /**
     * The snapshot does not distinguish IF NOT EXISTS, so a definition of a relation that may exist leaves it unknown.
     */
    #[Test]
    #[DataProvider('redefinitions')]
    public function itForgetsARelationRawSqlMayRedefine(string $statement): void
    {
        $aggregator = $this->aggregate(<<<PHP
            Schema::create('users', fn (Blueprint \$table) => \$table->string('name'));

            {$statement}
        PHP);

        $this->assertSame([], $this->columns($aggregator, 'users'));
        $this->assertFalse($this->table($aggregator, 'users')->complete);
    }

    /** @return iterable<string, array{string}> */
    public static function redefinitions(): iterable
    {
        yield 'if not exists' => ["DB::statement('CREATE TABLE IF NOT EXISTS users (id int)');"];
        yield 'drop and recreate' => ["DB::unprepared('DROP TABLE users; CREATE TABLE users (id int)');"];
        yield 'case variant' => ["DB::statement('CREATE TABLE Users (id int)');"];
    }

    /**
     * MySQL compares table names without case on some servers, so changing one spelling forgets the others.
     */
    #[Test]
    public function itForgetsMySqlCaseVariantsAChangeMayReach(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));
            Schema::create('posts', fn (Blueprint $table) => $table->string('title'));

            DB::statement('ALTER TABLE Users ADD COLUMN age int');

            Schema::table('POSTS', fn (Blueprint $table) => $table->string('body'));
        PHP);

        $this->assertSame([], $this->columns($aggregator, 'users'));
        $this->assertSame([], $this->columns($aggregator, 'posts'));
        $this->assertSame(['body' => ['string', false]], $this->columns($aggregator, 'POSTS'));
    }

    /**
     * SQLite compares names without case, so its identities do too.
     */
    #[Test]
    public function itMatchesSqliteNamesWithoutCase(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('Users', fn (Blueprint $table) => $table->string('name'));
            Schema::table('users', fn (Blueprint $table) => $table->string('email'));
        PHP, 'sqlite');

        $this->assertSame(['name' => ['string', false], 'email' => ['string', false]], $this->columns($aggregator, 'USERS', 'sqlite'));
    }

    /**
     * MySQL and SQLite match the column a rename, drop or change() names in any letter case.
     */
    #[Test]
    public function itMatchesChangedColumnsWithoutCase(): void
    {
        foreach (['mysql', 'sqlite'] as $connection) {
            $aggregator = $this->aggregate(<<<'PHP'
                Schema::create('users', function (Blueprint $table) {
                    $table->string('Name');
                    $table->string('Email');
                    $table->string('Title');
                });

                Schema::table('users', function (Blueprint $table) {
                    $table->renameColumn('name', 'full_name');
                    $table->dropColumn('email');
                });
            PHP, $connection);

            $this->assertSame(['Title' => ['string', false], 'full_name' => ['string', false]], $this->columns($aggregator, 'users', $connection), $connection);

            // The spelling a column keeps after change() depends on the database.
            $aggregator = $this->aggregate("Schema::table('users', fn (Blueprint \$table) => \$table->text('title')->change());", $connection, $aggregator);

            $this->assertSame(['full_name' => ['string', false]], $this->columns($aggregator, 'users', $connection), $connection);
            $this->assertFalse($this->table($aggregator, 'users', $connection)->complete);
        }
    }

    /**
     * addColumn() merges literal parameters over its type and name, and the chain's modifiers override them.
     */
    #[Test]
    public function itAppliesAddColumnParameters(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', function (Blueprint $table) {
                $table->addColumn('string', 'name', ['nullable' => true]);
                $table->addColumn('string', 'email', ['nullable' => true])->nullable(false);
                $table->addColumn('string', 'replaced', ['type' => 'integer', 'name' => 'votes', 'unsigned' => true]);
            });

            Schema::create('posts', function (Blueprint $table) {
                $table->string('title');
                $table->addColumn('string', 'body', $this->parameters);
            });
        PHP, members: 'public array $parameters = [];');

        $this->assertSame(
            ['name' => ['string', true], 'email' => ['string', false], 'votes' => ['int<0, max>', false]],
            $this->columns($aggregator, 'users'),
        );
        // Unknown parameters can set any attribute, so the table is unknown.
        $this->assertFalse($this->table($aggregator, 'posts')->complete);
        $this->assertSame([], $this->columns($aggregator, 'posts'));
    }

    /**
     * A column's Fluent mutators can set any attribute, so the table is unknown, while a foreign key's keep the column.
     */
    #[Test]
    public function itForgetsATableWhoseColumnAFluentMutatorChanges(): void
    {
        foreach ([
            'fill' => "\$table->string('name')->fill(['nullable' => true]);",
            'set' => "\$table->string('name')->set('type', 'integer');",
            'offsetSet' => "\$table->string('name')->offsetSet('nullable', true);",
            'offsetUnset' => "\$table->string('name')->nullable()->offsetUnset('nullable');",
            'dynamic' => "\$table->string('name')->{\$modifier}();",
            'foreign key' => "\$table->foreignId('user_id')->constrained()->fill(['onDelete' => 'cascade']);",
        ] as $case => $statement) {
            $aggregator = $this->aggregate(<<<PHP
                Schema::create('users', function (Blueprint \$table) {
                    {$statement}
                });
            PHP);

            $this->assertSame($case === 'foreign key', $this->table($aggregator, 'users')->complete, $case);
            $this->assertSame($case === 'foreign key' ? ['user_id' => ['int<0, max>|numeric-string', false]] : [], $this->columns($aggregator, 'users'), $case);
        }
    }

    /**
     * A type() modifier replaces the column's type; a type that is not constant leaves it unknown.
     */
    #[Test]
    public function itAppliesTheTypeModifier(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', function (Blueprint $table) {
                $table->string('votes')->type('integer');
                $table->foreignIdFor(Author::class)->type('integer');
                $table->string('dynamic')->type($this->type);
            });
        PHP, members: 'public string $type = "integer";');

        $this->assertSame(
            ['votes' => ['int', false], 'author_id' => ['int', false], 'dynamic' => [null, false]],
            $this->columns($aggregator, 'users'),
        );
    }

    /**
     * A foreign ID column's constrained() and references() return its foreign key, so the calls after them leave the
     * column alone. On another column they are attributes that return the column.
     */
    #[Test]
    public function itAppliesOnlyTheColumnModifiersBeforeAForeignKey(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('posts', function (Blueprint $table) {
                $table->foreignId('user_id')->constrained()->nullable();
                $table->foreignId('editor_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignUuid('owner_id')->references('id')->on('owners')->nullable();
                $table->unsignedBigInteger('team_id')->references('id')->nullable();
            });
        PHP);

        $this->assertSame(
            [
                'user_id' => ['int<0, max>|numeric-string', false],
                'editor_id' => ['int<0, max>|numeric-string', true],
                'owner_id' => ['string', false],
                'team_id' => ['int<0, max>|numeric-string', true],
            ],
            $this->columns($aggregator, 'posts'),
        );
    }

    /**
     * Unlike upstream's drop, removeColumn() only cancels the definitions the Blueprint queued.
     */
    #[Test]
    public function itKeepsAColumnRemoveColumnCancels(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));

            Schema::table('users', function (Blueprint $table) {
                $table->integer('name')->change();
                $table->removeColumn('name')->string(...);
            });
        PHP);

        $this->assertSame(['name' => [null, true]], $this->columns($aggregator, 'users'));
        $this->assertTrue($this->table($aggregator, 'users')->complete);
    }

    /**
     * removeColumn() returns the Blueprint, so a call chained after it changes the table.
     */
    #[Test]
    public function itForgetsATableChangedAfterRemoveColumn(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));

            Schema::table('users', function (Blueprint $table) {
                $table->removeColumn('nickname')->string('email');
            });
        PHP);

        $this->assertSame([], $this->columns($aggregator, 'users'));
        $this->assertFalse($this->table($aggregator, 'users')->complete);
    }

    #[Test]
    public function itDecidesColumnGuardsAndFollowsBothOutcomesOtherwise(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', function (Blueprint $table) {
                $table->string('name');
                $table->string('nickname');
            });

            Schema::table('users', fn (Blueprint $table) => $table->removeColumn('nickname'));

            Schema::whenTableHasColumn('users', 'NAME', fn (Blueprint $table) => $table->string('present'));
            Schema::whenTableDoesntHaveColumn('users', 'missing', fn (Blueprint $table) => $table->string('absent'));
            Schema::whenTableHasColumn('users', 'missing', fn (Blueprint $table) => $table->string('skipped'));
            Schema::whenTableHasColumn('users', 'nickname', fn (Blueprint $table) => $table->string('undecided'));
            Schema::whenTableHasIndex('users', 'users_name_index', fn (Blueprint $table) => $table->string('indexed'));
        PHP);

        $this->assertSame([
            'name' => ['string', false],
            'nickname' => [null, true],
            'present' => ['string', false],
            'absent' => ['string', false],
            'undecided' => [null, true],
            'indexed' => [null, true],
        ], $this->columns($aggregator, 'users'));
        $this->assertTrue($this->table($aggregator, 'users')->complete);
    }

    #[Test]
    public function itJoinsBranchesAndEarlyReturns(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));

            if ($this->flag) {
                Schema::table('users', fn (Blueprint $table) => $table->string('both'));
            } else {
                Schema::table('users', function (Blueprint $table) {
                    $table->string('both');
                    $table->string('one');
                });
            }

            if ($this->flag) {
                return;
            }

            Schema::create('posts', fn (Blueprint $table) => $table->string('title'));
        PHP, members: 'public bool $flag = true;');

        $this->assertSame([
            'name' => ['string', false],
            'both' => ['string', false],
            'one' => [null, true],
        ], $this->columns($aggregator, 'users'));
        $this->assertTrue($this->table($aggregator, 'users')->complete);

        // A table one outcome created may not exist.
        $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts'));
        $this->assertFalse($this->table($aggregator, 'posts')->complete);
    }

    /**
     * Elseif and case conditions run on the way to later outcomes, but not after a condition that is certainly true.
     */
    #[Test]
    public function itAppliesTheConditionsEachOutcomeRuns(): void
    {
        $create = "Schema::create('users', fn (Blueprint \$table) => \$table->string('name'));";

        // The first outcome does not run the elseif condition; the case condition runs before any outcome.
        foreach ([
            'elseif' => ["if (\$this->flag) {\n} elseif (Schema::dropIfExists('users') === null) {\n}", ['name' => [null, true]]],
            'switch case' => ["switch (\$this->flag) {\n    case Schema::dropIfExists('users') === null:\n        break;\n}", []],
        ] as $case => [$statements, $columns]) {
            $aggregator = $this->aggregate("{$create}\n{$statements}", members: 'public bool $flag = true;');

            $this->assertSame($columns, $this->columns($aggregator, 'users'), $case);
            $this->assertFalse($this->table($aggregator, 'users')->complete, $case);
        }

        $aggregator = $this->aggregate(<<<PHP
            {$create}

            if (Schema::hasTable('users')) {
                Schema::table('users', fn (Blueprint \$table) => \$table->string('email'));
            } elseif (Schema::dropIfExists('users') === null) {
            }
        PHP);

        $this->assertSame(['name' => ['string', false], 'email' => ['string', false]], $this->columns($aggregator, 'users'));
        $this->assertTrue($this->table($aggregator, 'users')->complete);
    }

    /**
     * Blueprint commands run once the callback returns, so a guard on the callback's own table reads it as it was before them.
     */
    #[Test]
    public function itDecidesGuardsInABlueprintCallbackFromTheTableBeforeIt(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', function (Blueprint $table) {
                $table->string('name');
                $table->string('status');
            });

            Schema::table('users', function (Blueprint $table) {
                if (Schema::hasColumn('users', 'status')) {
                    $table->dropColumn('status');
                }

                if (Schema::hasColumn('users', 'status')) {
                    $table->string('state');
                }
            });

            Schema::create('posts', function (Blueprint $table) {
                $table->string('title');

                if (! Schema::hasTable('posts')) {
                    $table->string('body');
                }
            });
        PHP);

        $this->assertSame(['name' => ['string', false], 'state' => ['string', false]], $this->columns($aggregator, 'users'));
        $this->assertTrue($this->table($aggregator, 'users')->complete);
        $this->assertSame(['title' => ['string', false], 'body' => ['string', false]], $this->columns($aggregator, 'posts'));
        $this->assertTrue($this->table($aggregator, 'posts')->complete);

        // Another Schema::table() call runs at once, so the table is not known before the guard.
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));

            Schema::table('users', function (Blueprint $table) {
                Schema::table('users', fn (Blueprint $inner) => $inner->string('nickname'));

                if (Schema::hasColumn('users', 'nickname')) {
                    $table->string('alias');
                }
            });
        PHP);

        $this->assertSame(['alias' => [null, true]], $this->columns($aggregator, 'users'));
        $this->assertFalse($this->table($aggregator, 'users')->complete);

        // Connections whose migrations run on one connection can resolve the same name to different tables.
        $mysql = config('database.connections.mysql');

        $aggregator = $this->withConfig(
            ['database.connections.mysql_other' => [...$mysql, 'database' => 'other', 'migrations_connection' => 'mysql']],
            fn (): SchemaAggregator => $this->aggregate(<<<'PHP'
                Schema::create('users', fn (Blueprint $table) => $table->string('name'));
                Schema::connection('mysql_other')->create('users', fn (Blueprint $table) => $table->string('email'));

                Schema::table('users', function (Blueprint $table) {
                    if (Schema::connection('mysql_other')->hasColumn('users', 'email')) {
                        $table->string('alias');
                    }
                });
            PHP),
        );

        $this->assertSame(['name' => ['string', false], 'alias' => ['string', false]], $this->columns($aggregator, 'users'));
        $this->assertTrue($this->table($aggregator, 'users')->complete);

        $aggregator = $this->withConfig(
            [
                'database.connections.pgsql_a' => ['driver' => 'pgsql', 'search_path' => 'a'],
                'database.connections.pgsql_b' => ['driver' => 'pgsql', 'search_path' => 'b', 'migrations_connection' => 'pgsql_a'],
            ],
            fn (): SchemaAggregator => $this->aggregate(<<<'PHP'
                Schema::create('a.users', fn (Blueprint $table) => $table->string('name'));
                Schema::create('b.users', fn (Blueprint $table) => $table->string('email'));

                Schema::table('users', function (Blueprint $table) {
                    if (Schema::connection('pgsql_b')->hasColumn('users', 'email')) {
                        $table->string('alias');
                    }
                });
            PHP, 'pgsql_a'),
        );

        $this->assertSame(['name' => ['string', false], 'alias' => ['string', false]], $this->columns($aggregator, 'a.users', 'pgsql_a'));
        $this->assertTrue($this->table($aggregator, 'a.users', 'pgsql_a')->complete);

        // A queued drop or rename changes which tables exist only once the callback returns, so the
        // facts cannot decide guards on any name or connection the change reaches until then.
        $aggregator = $this->withConfig(
            [
                'database.connections.pgsql_ab' => ['driver' => 'pgsql', 'search_path' => 'a,b'],
                'database.connections.pgsql_ac' => ['driver' => 'pgsql', 'search_path' => 'a,c', 'migrations_connection' => 'pgsql_ab'],
            ],
            fn (): SchemaAggregator => $this->aggregate(<<<'PHP'
                Schema::create('a.users', fn (Blueprint $table) => $table->string('name'));
                Schema::create('a.posts', fn (Blueprint $table) => $table->string('legacy'));

                Schema::table('users', function (Blueprint $table) {
                    $table->drop();

                    if (Schema::connection('pgsql_ac')->hasTable('users')) {
                        Schema::table('a.posts', fn (Blueprint $posts) => $posts->dropColumn('legacy'));
                    }
                });
            PHP, 'pgsql_ab'),
        );

        $this->assertSame(['legacy' => [null, true]], $this->columns($aggregator, 'a.posts', 'pgsql_ab'));
        $this->assertFalse($this->table($aggregator, 'a.posts', 'pgsql_ab')->complete);

        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));

            Schema::create('posts', function (Blueprint $table) {
                $table->string('title');
                $table->string('legacy');
            });

            Schema::table('users', function (Blueprint $table) {
                $table->rename('people');

                if (! Schema::hasTable('people')) {
                    Schema::table('posts', fn (Blueprint $posts) => $posts->dropColumn('legacy'));
                }
            });
        PHP);

        $this->assertSame(['title' => [null, true], 'legacy' => [null, true]], $this->columns($aggregator, 'posts'));
        $this->assertFalse($this->table($aggregator, 'posts')->complete);
        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'people'));
        $this->assertTrue($this->table($aggregator, 'people')->complete);
    }

    #[Test]
    public function itAppliesSchemaCallsToEachTableInALiteralList(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('tenants', fn (Blueprint $table) => $table->string('slug'));

            foreach (['access_tokens', 'refresh_tokens'] as $name) {
                Schema::create($name, fn (Blueprint $table) => $table->string('token'));
            }

            foreach (['access_tokens', 'refresh_tokens'] as $name) {
                Schema::table($name, fn (Blueprint $table) => $table->string('issuer')->nullable());
            }
        PHP);

        foreach (['access_tokens', 'refresh_tokens'] as $name) {
            $this->assertSame(['token' => ['string', false], 'issuer' => ['string', true]], $this->columns($aggregator, $name));
            $this->assertTrue($this->table($aggregator, $name)->complete);
        }

        $this->assertSame(['slug' => ['string', false]], $this->columns($aggregator, 'tenants'));
        $this->assertTrue($this->table($aggregator, 'tenants')->complete);
    }

    #[Test]
    #[DataProvider('unknownTableLoops')]
    public function itForgetsSchemaChangesInUnknownTableLoops(string $iteration, string $extraStatement = ''): void
    {
        $aggregator = $this->aggregate(<<<PHP
            foreach ({$iteration}) {
                {$extraStatement}
                Schema::table(\$name, fn (Blueprint \$table) => \$table->string('issuer'));
            }
        PHP);

        $this->assertFalse($this->schema($aggregator)->complete);
    }

    /** @return iterable<string, array{string, 1?: string}> */
    public static function unknownTableLoops(): iterable
    {
        yield 'dynamic name' => ["['orders', \$this->table] as \$name"];
        yield 'duplicate key' => ["[0 => 'orders', 0 => 'invoices'] as \$name"];
        yield 'by reference' => ["['orders'] as &\$name"];
        yield 'reassigned name' => ["['orders'] as \$name", '$name = $this->table;'];
    }

    #[Test]
    public function itForgetsWhatASwitchLeftPartwayChanges(): void
    {
        $members = 'public bool $flag = true; public array $items = [];';

        foreach ([
            'if' => "if (\$this->flag) {\n    break;\n}",
            'nested loop' => "foreach (\$this->items as \$item) {\n    break 2;\n}",
        ] as $case => $exit) {
            $aggregator = $this->aggregate(<<<PHP
                Schema::create('users', fn (Blueprint \$table) => \$table->string('name'));

                switch (\$this->flag) {
                    default:
                        {$exit}

                        Schema::table('users', fn (Blueprint \$table) => \$table->string('email'));
                }
            PHP, members: $members);

            $this->assertSame([], $this->columns($aggregator, 'users'), $case);
            $this->assertFalse($this->table($aggregator, 'users')->complete, $case);
        }

        // A break that leaves only a nested loop or switch keeps the case going.
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));

            switch ($this->flag) {
                default:
                    foreach ($this->items as $item) {
                        break;
                    }

                    switch ($this->flag) {
                        case true:
                            if ($this->flag) {
                                break;
                            }
                    }

                    Schema::table('users', fn (Blueprint $table) => $table->string('email'));
            }
        PHP, members: $members);

        $this->assertSame(['name' => ['string', false], 'email' => ['string', false]], $this->columns($aggregator, 'users'));
        $this->assertTrue($this->table($aggregator, 'users')->complete);
    }

    #[Test]
    public function itAppliesHelperMethodsAndForeignKeyFreeCallbacks(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            $this->createUsers();
            $this::addNickname();

            Schema::withoutForeignKeyConstraints(function () {
                Schema::table('users', fn (Blueprint $table) => $table->string('email'));
            });
        PHP, members: <<<'PHP'
            private function createUsers(): void
            {
                Schema::create('users', fn (Blueprint $table) => $table->string('name'));

                $this->createUsers();
            }

            private function addNickname(): void
            {
                Schema::table('users', fn (Blueprint $table) => $table->string('nickname'));
            }
        PHP);

        $this->assertSame(['name' => ['string', false], 'nickname' => ['string', false], 'email' => ['string', false]], $this->columns($aggregator, 'users'));
    }

    /**
     * The migrator runs inherited code too: self:: names the declaring class, while static:: and $this name the migration.
     */
    #[Test]
    public function itAppliesInheritedMigrationCode(): void
    {
        $aggregator = $this->apply(<<<'PHP'
            return new class extends LayeredMigration
            {
                protected $connection = 'mysql';

                protected function createLayer(): void
                {
                    Schema::create('child_layers', fn (Blueprint $table) => $table->string('name'));
                }
            };
            PHP);

        foreach (['base_layers', 'child_layers', 'parts'] as $table) {
            $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, $table));
        }
    }

    /**
     * A method calling the parent method it overrides is not recursion.
     */
    #[Test]
    public function itAppliesParentMethodsTheMigrationOverrides(): void
    {
        $aggregator = $this->apply(<<<'PHP'
            return new class extends LayeredMigration
            {
                protected $connection = 'mysql';

                public function up(): void
                {
                    $this->createWidgets();
                }

                protected function createWidgets(): void
                {
                    parent::createWidgets();

                    Schema::table('widgets', fn (Blueprint $table) => $table->string('color'));
                }
            };
            PHP);

        $this->assertSame(['name' => ['string', false], 'color' => ['string', false]], $this->columns($aggregator, 'widgets'));
    }

    /**
     * PHP runs the private method of the class whose code calls it, not the migration's own.
     */
    #[Test]
    public function itAppliesThePrivateMethodOfTheCallingClass(): void
    {
        $aggregator = $this->apply(<<<'PHP'
            return new class extends LayeredMigration
            {
                protected $connection = 'mysql';

                private function createLedgers(): void
                {
                    Schema::create('child_ledgers', fn (Blueprint $table) => $table->string('name'));
                }
            };
            PHP);

        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'ledgers'));
        $this->assertNull($this->columns($aggregator, 'child_ledgers'));
    }

    /**
     * A recursive call is detected by the method's declaration, whatever parsing returns for its file.
     */
    #[Test]
    public function itStopsAtRecursiveInheritedHelpers(): void
    {
        $aggregator = $this->apply(<<<'PHP'
            return new class extends LayeredMigration
            {
                protected $connection = 'mysql';

                public function up(): void
                {
                    Schema::create('posts', fn (Blueprint $table) => $table->string('title'));

                    $this->createGadgets();
                }
            };
            PHP);

        $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts'));
    }

    /**
     * An inherited helper's builder variables select each calling migration's connection.
     */
    #[Test]
    public function itAppliesInheritedBuilderVariablesOnEachMigrationsConnection(): void
    {
        $aggregator = null;

        foreach (['mysql', 'sqlite'] as $connection) {
            $aggregator = $this->apply(<<<PHP
                return new class extends LayeredMigration
                {
                    protected \$connection = '{$connection}';

                    public function up(): void
                    {
                        \$this->createGizmos();
                    }
                };
                PHP, $aggregator);
        }

        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'gizmos'));
        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'gizmos', 'sqlite'));
    }

    /**
     * A closure, or a callable array naming one of the migration's methods, runs where the analysis cannot follow it.
     */
    #[Test]
    public function itForgetsTablesInheritedHelpersChangeWhereTheyCannotBeFollowed(): void
    {
        foreach ([
            'DB::transaction(fn () => $this->createWidgets());',
            "call_user_func([\$this, 'createWidgets']);",
            "call_user_func([self::class, 'createWidgets']);",
            "call_user_func([static::class, 'createWidgets']);",
            "call_user_func([parent::class, 'createWidgets']);",
        ] as $statement) {
            $aggregator = $this->apply(<<<PHP
                return new class extends LayeredMigration
                {
                    protected \$connection = 'mysql';

                    public function up(): void
                    {
                        Schema::create('widgets', fn (Blueprint \$table) => \$table->string('label'));
                        Schema::create('posts', fn (Blueprint \$table) => \$table->string('title'));

                        {$statement}
                    }
                };
                PHP);

            $this->assertFalse($this->table($aggregator, 'widgets')->complete, $statement);
            $this->assertTrue($this->table($aggregator, 'posts')->complete, $statement);
        }
    }

    /**
     * A dynamic method name can run any of the migration's methods, which can change any connection or the morph key type.
     */
    #[Test]
    public function itForgetsEveryConnectionForADynamicMethodName(): void
    {
        foreach (['$this->{$this->method}();', 'static::{$this->method}();', 'call_user_func([$this, $this->method]);'] as $statement) {
            $aggregator = $this->aggregate(<<<PHP
                Schema::connection('sqlite')->create('posts', fn (Blueprint \$table) => \$table->string('title'));

                {$statement}

                Schema::create('comments', fn (Blueprint \$table) => \$table->morphs('commentable'));
            PHP, members: <<<'PHP'
                public string $method = 'useUuids';

                private function useUuids(): void
                {
                    Schema::morphUsingUuids();
                }
            PHP);

            $this->assertFalse($this->schema($aggregator)->complete, $statement);
            $this->assertFalse($this->schema($aggregator, 'sqlite')->complete, $statement);
            $this->assertSame(['commentable_type' => ['string', false], 'commentable_id' => [null, false]], $this->columns($aggregator, 'comments'), $statement);
        }
    }

    /**
     * A dynamic Schema builder method can change any relation of its connection, or the morph key type.
     */
    #[Test]
    public function itForgetsTheConnectionADynamicSchemaMethodRunsOn(): void
    {
        foreach (["Schema::{\$this->method}('users');", "\$schema = Schema::connection('mysql');\n\$schema->{\$this->method}('users');"] as $statement) {
            $aggregator = $this->aggregate(<<<PHP
                Schema::connection('sqlite')->create('posts', fn (Blueprint \$table) => \$table->string('title'));
                Schema::create('users', fn (Blueprint \$table) => \$table->string('name'));

                {$statement}

                Schema::create('comments', fn (Blueprint \$table) => \$table->morphs('commentable'));
            PHP, members: "public string \$method = 'drop';");

            $this->assertFalse($this->schema($aggregator)->complete, $statement);
            $this->assertTrue($this->schema($aggregator, 'sqlite')->complete, $statement);
            $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts', 'sqlite'), $statement);
            $this->assertSame(['commentable_type' => ['string', false], 'commentable_id' => [null, false]], $this->columns($aggregator, 'comments'), $statement);
        }
    }

    #[Test]
    public function itForgetsEveryConnectionWhenInheritedCodeCannotBeRead(): void
    {
        $aggregator = $this->aggregate("Schema::create('users', fn (Blueprint \$table) => \$table->string('name'));");

        $this->apply(<<<'PHP'
            return new class extends MissingMigration
            {
                public function up(): void
                {
                    $this->createWidgets();
                }
            };
            PHP, $aggregator);

        $this->assertFalse($this->schema($aggregator)->complete);
    }

    /**
     * A trait alias supplies up() or a helper from a method of another name, which is not followed.
     */
    #[Test]
    #[DataProvider('aliasedTraitMethods')]
    public function itForgetsEveryConnectionWhenATraitAliasSuppliesTheMethod(string $members): void
    {
        $aggregator = $this->aggregate("Schema::create('users', fn (Blueprint \$table) => \$table->string('name'));");

        $this->apply(<<<PHP
            return new class extends Migration
            {
                {$members}
            };
            PHP, $aggregator);

        $this->assertFalse($this->schema($aggregator)->complete);
    }

    /** @return iterable<string, array{string}> */
    public static function aliasedTraitMethods(): iterable
    {
        yield 'up' => ['use CreatesParts { createParts as public up; }'];
        yield 'helper' => ['use CreatesParts { createParts as makeParts; } public function up(): void { $this->makeParts(); }'];
    }

    /**
     * Closures run where the analysis cannot follow, so what they change is unknown.
     */
    #[Test]
    public function itForgetsTablesUnfollowedClosuresChange(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('posts', fn (Blueprint $table) => $table->string('title'));

            DB::transaction(fn () => Schema::create('users', fn (Blueprint $table) => $table->id()));
        PHP);

        $this->assertSame([], $this->columns($aggregator, 'users'));
        $this->assertFalse($this->table($aggregator, 'users')->complete);
        $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts'));
        $this->assertTrue($this->schema($aggregator)->complete);
    }

    #[Test]
    public function itIgnoresDiscardedFirstClassCallables(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));

            Schema::table(...);

            Schema::table('users', function (Blueprint $table) {
                $table->string(...);
                $table->string('email')->nullable(...);
            });
        PHP);

        $this->assertSame(['name' => ['string', false], 'email' => ['string', false]], $this->columns($aggregator, 'users'));
        $this->assertTrue($this->table($aggregator, 'users')->complete);
    }

    /**
     * A kept callable can run later where the analysis cannot see it.
     */
    #[Test]
    public function itForgetsWhatKeptFirstClassCallablesCanChange(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));
            Schema::create('posts', fn (Blueprint $table) => $table->string('title'));

            Schema::table('users', function (Blueprint $table) {
                $add = $table->string(...);
            });
        PHP);

        $this->assertSame([], $this->columns($aggregator, 'users'));
        $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts'));

        foreach (['$create = Schema::create(...);', '$run = DB::statement(...);'] as $statement) {
            $aggregator = $this->aggregate(<<<PHP
                Schema::create('posts', fn (Blueprint \$table) => \$table->string('title'));

                {$statement}
            PHP);

            $this->assertNull($this->columns($aggregator, 'posts'), $statement);
            $this->assertFalse($this->schema($aggregator)->complete, $statement);
        }
    }

    /**
     * Only MySQL reads the sign, so an unknown sign only makes its column's type unknown there.
     */
    #[Test]
    public function itForgetsTheTypeOfAColumnWithAnUnknownSign(): void
    {
        foreach (['mysql' => [null, false], 'pgsql' => ['int', false]] as $connection => $expected) {
            $aggregator = $this->aggregate(<<<'PHP'
                Schema::create('users', function (Blueprint $table) {
                    $table->string('name');
                    $table->integer('votes')->unsigned($this->unsigned);
                });
            PHP, $connection, members: 'public bool $unsigned = true;');

            $this->assertSame(['name' => ['string', false], 'votes' => $expected], $this->columns($aggregator, 'users', $connection), $connection);
        }
    }

    /**
     * Like raw CREATE EXTENSION, an extension can create relations the analysis does not know.
     */
    #[Test]
    public function itForgetsTheConnectionAnExtensionIsEnsuredOn(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));

            Schema::ensureExtensionExists('vector');
        PHP, 'pgsql');

        $this->assertNull($this->columns($aggregator, 'users', 'pgsql'));
        $this->assertFalse($this->schema($aggregator, 'pgsql')->complete);
    }

    #[Test]
    public function itAppliesStatementsToTheConnectionTheyRunOn(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('users', fn (Blueprint $table) => $table->string('name'));

            Schema::connection('sqlite')->create('posts', fn (Blueprint $table) => $table->string('title'));
        PHP, 'pgsql');

        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'users', 'pgsql'));
        $this->assertNull($this->columns($aggregator, 'posts', 'pgsql'));
        $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts', 'sqlite'));
    }

    /**
     * A migration that chooses its connection in a way the analysis cannot read could change any connection.
     *
     * @param array<string, string> $config
     */
    #[Test]
    #[DataProvider('connectionMethods')]
    public function itEvaluatesTheConnectionGetConnectionReturns(string $method, array $config, ?string $expected): void
    {
        $aggregator = $this->withConfig($config, fn (): SchemaAggregator => $this->aggregate(<<<'PHP'
            Schema::create('posts', fn (Blueprint $table) => $table->string('title'));
        PHP, null, $this->aggregate("Schema::create('users', fn (Blueprint \$table) => \$table->string('name'));"), $method));

        if ($expected === null) {
            $this->assertNull($this->columns($aggregator, 'users'));
            $this->assertFalse($this->schema($aggregator)->complete);
        } else {
            $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'users'));
            $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts', $expected === 'default' ? config('database.default') : $expected));
        }
    }

    /**
     * @return iterable<string, array{string, array<string, string>, ?string}> the getConnection() method, the config
     *                                                                         values and the connection, null when unknown
     */
    public static function connectionMethods(): iterable
    {
        $coalesce = "public function getConnection(): ?string { return \$this->connection ?? config('schema_aggregator.connection'); }";
        $typed = "public function getConnection(): string { return config()->string('schema_aggregator.connection'); }";
        $nullable = "public function getConnection(): ?string { return config()->nullableString('schema_aggregator.connection'); }";

        yield 'property or configured connection' => [$coalesce, ['schema_aggregator.connection' => 'pgsql'], 'pgsql'];
        yield 'property or missing config' => [$coalesce, [], 'default'];
        yield 'typed configured connection' => [$typed, ['schema_aggregator.connection' => 'pgsql'], 'pgsql'];
        yield 'typed missing config' => [$typed, [], null];
        yield 'nullable named connection' => [$nullable, ['schema_aggregator.connection' => 'pgsql'], 'pgsql'];
        yield 'nullable configured null' => [$nullable, ['schema_aggregator.connection' => null], 'default'];
        yield 'nullable missing required key' => [$nullable, [], null];
        yield 'nullable explicit null default' => ["public function getConnection(): ?string { return Config::nullableString('schema_aggregator.connection', null); }", [], 'default'];
        yield 'facade default' => ["public function getConnection(): ?string { return Config::get('schema_aggregator.connection', 'pgsql'); }", [], 'pgsql'];
        yield 'null for a string return type' => ["public function getConnection(): string { return config('schema_aggregator.connection'); }", [], null];
        yield 'unreadable' => ['public function getConnection(): ?string { return $this->name(); }', [], null];
    }

    /**
     * A connection property the migration sets at runtime could select any connection, unless only down() sets it.
     */
    #[Test]
    public function itForgetsTheConnectionAMigrationSetsAtRuntime(): void
    {
        $migrations = [
            'constructor' => ['protected $connection = null; public function __construct() { $this->connection = config("schema_aggregator.connection"); }', ''],
            'up' => ['protected $connection = null;', '$this->connection ??= "sqlite";'],
            'promoted' => ['public function __construct(protected ?string $connection = null) {}', ''],
            'trait' => ['use SelectsConnection;', ''],
            'down only' => ['protected $connection = null; public function down(): void { $this->connection = "sqlite"; }', ''],
        ];

        foreach ($migrations as $case => [$members, $up]) {
            $aggregator = $this->apply(<<<PHP
                return new class extends Migration
                {
                    {$members}

                    public function up(): void
                    {
                        {$up}
                        Schema::create('posts', fn (Blueprint \$table) => \$table->string('title'));
                    }
                };
            PHP, $this->aggregate("Schema::create('users', fn (Blueprint \$table) => \$table->string('name'));", config('database.default')));

            $known = $case === 'down only';

            $this->assertSame($known, $this->schema($aggregator, config('database.default'))->complete, $case);
            $this->assertSame($known ? ['title' => ['string', false]] : null, $this->columns($aggregator, 'posts', config('database.default')), $case);
        }
    }

    #[Test]
    public function itReadsTheEffectiveMigrationConnection(): void
    {
        $default = config('database.default');

        $this->withConfig(['billing.connection' => 'pgsql'], function () use ($default): void {
            foreach ([
                'framework default' => ['Migration', '', $default],
                'inherited property' => ['ConnectionPropertyMigration', '', 'pgsql'],
                'child property' => ['ConnectionPropertyMigration', 'protected ?string $connection = "mysql";', 'mysql'],
                'inherited getter' => ['ConnectionMethodMigration', '', 'pgsql'],
                'inherited config getter' => ['BillingMigration', '', 'pgsql'],
                'trait config getter' => ['Migration', 'use UsesBillingConnection;', 'pgsql'],
                'trait method' => ['Migration', 'use ChoosesConnection;', 'pgsql'],
                'nested trait method' => ['Migration', 'use NestedChoosesConnection;', 'pgsql'],
                'trait overriding parent default' => ['Migration', 'use DefinesConnection;', 'pgsql'],
                'trait property' => ['ConnectionPropertyMigration', 'use DefinesConnection;', 'pgsql'],
                'runtime writer' => ['ConnectionWritingMigration', '', null],
                'uninitialized' => ['Migration', 'protected ?string $connection;', null],
                'local hook' => ['Migration', 'protected ?string $connection = null { get => $this->connection ?? "pgsql"; }', null],
                'inherited hook' => ['HookedConnectionMigration', 'protected ?string $connection = null;', null],
                'unreadable inherited getter' => ['SentinelMigration', '', null],
                'trait alias' => ['Migration', 'use NamesConnection { connectionName as getConnection; }', null],
            ] as $case => [$parent, $members, $target]) {
                $aggregator = $this->apply(<<<PHP
                    return new class extends {$parent} {
                        {$members}
                        public function up(): void
                        {
                            Schema::create('posts', fn (Blueprint \$table) => \$table->string('title'));
                        }
                    };
                    PHP, $this->aggregate("Schema::create('users', fn (Blueprint \$table) => \$table->string('name'));", $default));

                $this->assertSame($target !== null, $this->schema($aggregator, $default)->complete, $case);
                $this->assertSame($target === null ? null : ['title' => ['string', false]], $this->columns($aggregator, 'posts', $target ?? $default), $case);
            }
        });
    }

    #[Test]
    public function itUsesMappedConnectionsOnlyForTheEffectiveGetter(): void
    {
        $resolver = new ConnectionConfigResolver([SentinelMigration::class => BillingConfiguration::class . '@connection']);
        $aggregator = $this->apply(<<<'PHP'
            return new class extends SentinelMigration {
                public function up(): void {
                    Schema::connection($this->getConnection())->create('mapped', fn (Blueprint $table) => $table->string('name'));
                }
            };
            PHP, resolver: $resolver);
        $this->apply(<<<'PHP'
            return new class extends SentinelMigration {
                public function getConnection(): string { return 'mysql'; }
                public function up(): void { Schema::create('local', fn (Blueprint $table) => $table->string('name')); }
            };
            PHP, $aggregator);

        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'mapped', 'pgsql'));
        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'local'));
        $this->assertSame(0, SentinelMigration::$executions);
    }

    #[Test]
    public function itSkipsMappedServicesBehindAFalseGuard(): void
    {
        $resolver = new ConnectionConfigResolver([SentinelMigration::class => BillingConfiguration::class . '@connection']);
        $aggregator = $this->apply(<<<'PHP'
            return new class extends SentinelMigration {
                public function shouldRun(): bool { return false; }
                public function up(): void { Schema::create('skipped', fn (Blueprint $table) => $table->id()); }
            };
            PHP, resolver: $resolver);

        $this->assertSame([], $resolver->getResolvedConnections());
        $this->assertSame([], $aggregator->connections);
        $this->assertSame(0, SentinelMigration::$executions);
    }

    #[Test]
    public function itDoesNotApplyAbstractMigrationDeclarations(): void
    {
        $aggregator = $this->apply(<<<'PHP'
            abstract class AbstractMigration extends Migration {
                public function up(): void {
                    Schema::connection('mysql')->create('skipped', fn (Blueprint $table) => $table->id());
                }
            }

            return new class extends Migration {};
            PHP);

        $this->assertSame([], $aggregator->connections);
    }

    #[Test]
    #[DataProvider('migrationGuards')]
    public function itAppliesOnlyTheOutcomesAllowedByTheMigrationGuard(string $parent, string $guard, array $config, ?bool $runs): void
    {
        $aggregator = $this->aggregate("Schema::create('posts', fn (Blueprint \$table) => \$table->string('title'));");

        $this->withConfig($config, fn () => $this->apply(<<<PHP
            return new class {$parent} {
                {$guard}
                public function up(): void {
                    Schema::connection('mysql')->table('posts', fn (Blueprint \$table) => \$table->string('extra'));
                }
            };
            PHP, $aggregator));

        $expected = ['title' => ['string', false]];
        if ($runs !== false) {
            $expected['extra'] = $runs === true ? ['string', false] : [null, true];
        }

        $this->assertSame($expected, $this->columns($aggregator, 'posts'));
    }

    /**
     * Get readable and undecidable migration guards.
     */
    public static function migrationGuards(): iterable
    {
        foreach ([
            'literal true' => ['true', [], true],
            'literal false' => ['false', [], false],
            'enabled in config' => ['Config::boolean("billing.enabled")', ['billing.enabled' => true], true],
            'disabled in config' => ['Config::boolean("billing.enabled")', ['billing.enabled' => false], false],
            'missing key with default' => ['config("billing.missing", false)', [], false],
            'missing key without default' => ['config()->get("billing.missing")', [], null],
            'non-boolean config value' => ['Config::get("billing.enabled", false)', ['billing.enabled' => 1], null],
            'configured model table matches inline' => ['(new (Config::string("billing.model")))->getTable() === "users"', ['billing.model' => Author::class], true],
            'configured model table mismatches inline' => ['(new (Config::string("billing.model")))->getTable() === "other_table"', ['billing.model' => Author::class], false],
            'configured model table not-identical' => ['(new (Config::string("billing.model")))->getTable() !== "other_table"', ['billing.model' => Author::class], true],
            'configured model table missing config' => ['(new (Config::string("billing.model")))->getTable() === "users"', [], null],
            'configured model table abstract class' => ['(new (Config::string("billing.model")))->getTable() === "users"', ['billing.model' => Person::class], null],
            'configured model table with custom getTable' => ['(new (Config::string("billing.model")))->getTable() === "users"', ['billing.model' => SchemaAggregatorCustomTableModel::class], null],
            'configured model table with custom constructor' => ['(new (Config::string("billing.model")))->getTable() === "users"', ['billing.model' => SchemaAggregatorConstructorTableModel::class], null],
            'service call' => ['app("feature")->enabled()', [], null],
        ] as $case => [$expression, $config, $runs]) {
            yield $case => ['extends Migration', "public function shouldRun(): bool { return {$expression}; }", $config, $runs];
        }

        yield 'configured model table via local variable matching' => [
            'extends Migration',
            'public function shouldRun(): bool { $model = Config::string("billing.model"); return (new $model)->getTable() === "users"; }',
            ['billing.model' => Author::class],
            true,
        ];
        yield 'configured model table via local variable mismatching' => [
            'extends Migration',
            'public function shouldRun(): bool { $model = Config::string("billing.model"); return (new $model)->getTable() === "other_table"; }',
            ['billing.model' => Author::class],
            false,
        ];
        yield 'configured model table with unused assignment' => [
            'extends Migration',
            'public function shouldRun(): bool { $ignored = Config::set("billing.model", "Other"); return (new (Config::string("billing.model")))->getTable() === "users"; }',
            ['billing.model' => Author::class],
            null,
        ];
        yield 'config boolean with unused assignment' => [
            'extends Migration',
            'public function shouldRun(): bool { $ignored = Config::set("billing.enabled", false); return Config::boolean("billing.enabled"); }',
            ['billing.enabled' => true],
            null,
        ];
        yield 'inherited guard' => ['extends BillingMigration', '', ['billing.enabled' => false], false];
        yield 'plain object' => ['', 'public function shouldRun(): bool { return false; }', [], true];
        yield 'unknown parent' => ['extends UnresolvedMigration', 'public function shouldRun(): bool { return false; }', [], null];
    }

    #[Test]
    public function itTracksConfiguredModelGuardSources(): void
    {
        $migration = <<<'PHP'
            return new class extends Migration {
                public function shouldRun(): bool
                {
                    $model = Config::string('billing.model');

                    return (new $model)->getTable() === 'other_table';
                }

                public function up(): void
                {
                    Schema::create('skipped', fn (Blueprint $table) => $table->id());
                }
            };
        PHP;

        $aggregator = $this->withConfig(
            ['billing.model' => Author::class],
            fn (): SchemaAggregator => $this->apply($migration),
        );

        $this->assertSame([], $aggregator->connections);
        $this->assertSame(
            $this->fileNames(Author::class, Person::class, KeyedByUuid::class, HasUuids::class, HasUniqueStringIds::class, TypedConstants::class),
            array_keys($aggregator->sources),
        );

        $indeterminate = $this->withConfig(
            ['billing.model' => SchemaAggregatorCustomTableModel::class],
            fn (): SchemaAggregator => $this->apply($migration),
        );

        $this->assertSame(
            $this->fileNames(SchemaAggregatorCustomTableModel::class),
            array_keys($indeterminate->sources),
        );
    }

    /**
     * Calls on a variable holding a builder are followed when every write selects one connection and
     * every other use calls a method on it.
     */
    #[Test]
    public function itFollowsSchemaBuildersHeldInVariables(): void
    {
        $aggregator = $this->withConfig(['schema_aggregator.connection' => 'pgsql'], fn (): SchemaAggregator => $this->aggregate(<<<'PHP'
            $schema = Schema::connection($this->getConnection());

            $schema->create('users', fn (Blueprint $table) => $table->string('name'));

            if (! $schema->hasTable('users')) {
                $schema->create('skipped', fn (Blueprint $table) => $table->string('name'));
            }

            $builder = DB::connection('sqlite')->getSchemaBuilder();
            $builder->create('posts', fn (Blueprint $table) => $table->string('title'));

            DB::connection('sqlite')->table('posts')->update(['title' => 'Draft']);
        PHP, members: <<<'PHP'
            public function getConnection(): string
            {
                return config()->string('schema_aggregator.connection');
            }
        PHP));

        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'users', 'pgsql'));
        $this->assertNull($this->columns($aggregator, 'skipped', 'pgsql'));
        $this->assertTrue($this->schema($aggregator, 'pgsql')->complete);
        $this->assertSame(['title' => ['string', false]], $this->columns($aggregator, 'posts', 'sqlite'));
    }

    /**
     * A builder or connection that escapes can change its connection wherever it is used.
     */
    #[Test]
    public function itForgetsTheConnectionsEscapedSelectorsReach(): void
    {
        $create = "Schema::create('accounts', fn (Blueprint \$table) => \$table->string('name'));\n"
            . "Schema::connection('pgsql')->create('users', fn (Blueprint \$table) => \$table->string('name'));";
        $helper = 'private function prepare(mixed $schema): void {}';

        foreach ([
            'argument' => "\$schema = Schema::connection('pgsql');\n\$this->prepare(\$schema);",
            'two connections' => "\$schema = Schema::connection('pgsql');\n\$schema = Schema::connection('sqlite');",
            'database connection' => "\$db = DB::connection('pgsql');",
            'kept callable' => '$select = Schema::connection(...);',
        ] as $case => $statements) {
            $aggregator = $this->aggregate("{$create}\n{$statements}", members: $helper);

            $this->assertNull($this->columns($aggregator, 'users', 'pgsql'), $case);
            $this->assertSame($case === 'kept callable', ! $this->schema($aggregator)->complete, $case);
        }

        // A later use forgets what the connection established since the selector escaped.
        foreach (["\$schema->drop('posts');", '$this->prepare($schema);'] as $use) {
            $aggregator = $this->aggregate(<<<PHP
                \$schema = Schema::connection('pgsql');
                \$this->prepare(\$schema);

                Schema::connection('pgsql')->create('posts', fn (Blueprint \$table) => \$table->string('title'));
                {$use}
            PHP, members: $helper);

            $this->assertNull($this->columns($aggregator, 'posts', 'pgsql'), $use);
        }

        // A closure that captures the variable uses it too.
        $aggregator = $this->aggregate(<<<'PHP'
            $schema = Schema::connection('pgsql');

            Schema::connection('pgsql')->create('users', fn (Blueprint $table) => $table->string('name'));
            Schema::withoutForeignKeyConstraints(function () use ($schema) {
                $schema->drop('users');
            });
        PHP);

        $this->assertNull($this->columns($aggregator, 'users', 'pgsql'));
    }

    #[Test]
    public function itFollowsTheMorphKeyType(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('int_tokens', fn (Blueprint $table) => $table->morphKey('user_id')->nullable()->index());

            Schema::morphUsingUuids();
            Schema::create('images', fn (Blueprint $table) => $table->morphs('imageable'));
            Schema::create('uuid_tokens', fn (Blueprint $table) => $table->morphKey('user_id'));

            Schema::morphUsingUlids();
            Schema::create('ulid_tokens', fn (Blueprint $table) => $table->morphKey('user_id')->nullable());

            Schema::defaultMorphKeyType($this->type);
            Schema::create('videos', fn (Blueprint $table) => $table->morphs('videoable'));
            Schema::create('dynamic_tokens', fn (Blueprint $table) => $table->morphKey('user_id'));
        PHP, members: "public string \$type = 'int';");

        $this->assertSame(['user_id' => ['int<0, max>|numeric-string', true]], $this->columns($aggregator, 'int_tokens'));
        $this->assertSame(['imageable_type' => ['string', false], 'imageable_id' => ['string', false]], $this->columns($aggregator, 'images'));
        $this->assertSame(['user_id' => ['string', false]], $this->columns($aggregator, 'uuid_tokens'));
        $this->assertSame(['user_id' => ['string', true]], $this->columns($aggregator, 'ulid_tokens'));
        $this->assertSame(['videoable_type' => ['string', false], 'videoable_id' => [null, false]], $this->columns($aggregator, 'videos'));
        $this->assertSame(['user_id' => [null, false]], $this->columns($aggregator, 'dynamic_tokens'));
    }

    /**
     * PostgreSQL applies ALTER TABLE without ONLY to the inheritance and partition descendants too.
     */
    #[Test]
    public function itForgetsTheDescendantsOfAChangedPostgresTable(): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            DB::unprepared(<<<'SQL'
                CREATE TABLE parents (id int);
                CREATE TABLE children (age int) INHERITS (parents);
                CREATE TABLE others (id int);
                CREATE TABLE measurements (taken date) PARTITION BY RANGE (taken);
                CREATE TABLE measurements_2026 PARTITION OF measurements FOR VALUES FROM ('2026-01-01') TO ('2027-01-01');
            SQL);

            DB::statement('ALTER TABLE parents ALTER COLUMN id TYPE bigint');

            Schema::table('measurements', fn (Blueprint $table) => $table->string('unit'));
        PHP, 'pgsql');

        $this->assertSame([], $this->columns($aggregator, 'parents', 'pgsql'));
        $this->assertSame([], $this->columns($aggregator, 'children', 'pgsql'));
        $this->assertFalse($this->table($aggregator, 'children', 'pgsql')->complete);
        $this->assertSame(['id' => ['int', true]], $this->columns($aggregator, 'others', 'pgsql'));
        $this->assertSame(['taken' => ['string', true], 'unit' => ['string', false]], $this->columns($aggregator, 'measurements', 'pgsql'));
        $this->assertSame([], $this->columns($aggregator, 'measurements_2026', 'pgsql'));
    }

    /**
     * An altered or dropped type makes only that type uncertain, which stops its search along the path
     * and is not bypassed through the base a domain column embeds. A type dropped from a schema off
     * the path cannot be one defined without a schema.
     */
    #[Test]
    public function itMakesOnlyTheUserTypesRawSqlChangesUncertain(): void
    {
        $aggregator = $this->withSearchPath(<<<'PHP'
            DB::unprepared(<<<'SQL'
                CREATE TYPE a.status AS ENUM ('old');
                CREATE TYPE b.status AS ENUM ('new');
                CREATE TYPE mood AS ENUM ('happy', 'sad');
                CREATE TYPE feeling AS ENUM ('good');
                CREATE DOMAIN a.code AS integer;
                CREATE DOMAIN a.tags AS integer[];
                CREATE TABLE a.people (mood mood NOT NULL, feeling feeling NOT NULL, code code NOT NULL, codes code[] NOT NULL, tags tags NOT NULL);
                CREATE TABLE a.others (name text NOT NULL);
            SQL);

            DB::statement('DROP TYPE a.status');
            DB::statement('CREATE TABLE b.items (status status NOT NULL)');
            DB::statement("ALTER TYPE a.mood ADD VALUE 'calm'");
            DB::statement('DROP TYPE c.feeling');
            DB::statement('ALTER DOMAIN code SET NOT NULL');
        PHP);

        $this->assertSame(['status' => ['mixed', false]], $this->columns($aggregator, 'b.items', 'pgsql_paths'));
        $this->assertSame([
            'mood' => ['mixed', false],
            'feeling' => ["'good'", false],
            'code' => ['mixed', false],
            'codes' => ['string', false],
            'tags' => ['string', false],
        ], $this->columns($aggregator, 'a.people', 'pgsql_paths'));
        $this->assertSame(['name' => ['string', false]], $this->columns($aggregator, 'a.others', 'pgsql_paths'));
        $this->assertTrue($this->schema($aggregator, 'pgsql_paths')->complete);
    }

    /**
     * A type that raw SQL with issues defines, or that one outcome defines, may exist in its schema.
     */
    #[Test]
    public function itStopsTheTypeSearchAtAnUncertainDefinition(): void
    {
        $aggregator = $this->withSearchPath(<<<'PHP'
            DB::unprepared(<<<'SQL'
                CREATE TYPE b.status AS ENUM ('new');
                CREATE TYPE b.level AS ENUM ('low');
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TYPE a.status AS ENUM ('draft');
                ALTER TYPE a.status ADD VALUE 'final';
            SQL);

            if ($this->flag) {
                DB::statement("CREATE TYPE a.level AS ENUM ('high')");
            }

            DB::statement('CREATE TABLE b.items (status status NOT NULL, level level NOT NULL)');
        PHP, members: 'public bool $flag = true;');

        $this->assertSame([
            'status' => ['mixed', false],
            'level' => ['mixed', false],
        ], $this->columns($aggregator, 'b.items', 'pgsql_paths'));
    }

    /**
     * @param array<string, array{?string, bool}> $expected
     */
    #[Test]
    #[DataProvider('blueprintTypes')]
    public function itMapsBlueprintTypesToTheTypesEachGrammarCreates(string $connection, array $expected): void
    {
        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('orders', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->boolean('active');
                $table->decimal('price', 8, 2);
                $table->json('meta');
                $table->uuid('token');
                $table->enum('status', ['draft', 'published']);
                $table->timestamp('created_at')->nullable();
            });
        PHP, $connection);

        $this->assertSame($expected, $this->columns($aggregator, 'orders', $connection));
    }

    /** @return iterable<string, array{string, array<string, array{?string, bool}>}> */
    public static function blueprintTypes(): iterable
    {
        yield 'mysql' => ['mysql', [
            'id' => ['int<0, max>|numeric-string', false],
            'name' => ['string', false],
            'active' => ['int', false],
            'price' => ['numeric-string', false],
            'meta' => ['string', false],
            'token' => ['string', false],
            'status' => ["'draft'|'published'", false],
            'created_at' => ['string', true],
        ]];
        yield 'pgsql' => ['pgsql', [
            'id' => ['int', false],
            'name' => ['string', false],
            'active' => ['bool', false],
            'price' => ['string', false],
            'meta' => ['string', false],
            'token' => ['string', false],
            'status' => ["'draft'|'published'", false],
            'created_at' => ['string', true],
        ]];
        yield 'sqlite' => ['sqlite', [
            'id' => ['int', false],
            'name' => ['string', false],
            'active' => ['int', false],
            'price' => ['float|int', false],
            'meta' => ['string', false],
            'token' => ['string', false],
            'status' => ["'draft'|'published'", false],
            'created_at' => ['string', true],
        ]];
    }

    /**
     * SQLite fetches a JSON number from a json or jsonb column as a PHP number.
     */
    #[Test]
    public function itReadsNumbersFromNativeSqliteJsonColumns(): void
    {
        $sqlite = config('database.connections.sqlite');

        $aggregator = $this->withConfig(
            ['database.connections.native_json' => [...$sqlite, 'use_native_json' => true, 'use_native_jsonb' => true]],
            fn (): SchemaAggregator => $this->aggregate(<<<'PHP'
                Schema::create('orders', function (Blueprint $table) {
                    $table->json('meta');
                    $table->jsonb('options');
                });
            PHP, 'native_json'),
        );

        $this->assertSame(
            ['meta' => ['float|int|string', false], 'options' => ['float|int|string', false]],
            $this->columns($aggregator, 'orders', 'native_json'),
        );
    }

    public function testRecordsCreatingMigrationFileAndPreservesItAcrossRenames(): void
    {
        $createFile = '/modules/billing/database/migrations/2024_01_01_000000_create_invoices_table.php';
        $alterFile = '/modules/billing/database/migrations/2024_01_02_000000_alter_invoices_table.php';
        $renameFile = '/modules/billing/database/migrations/2024_01_03_000000_rename_invoices_table.php';
        $blueprintRenameFile = '/modules/billing/database/migrations/2024_01_04_000000_archive_invoices_table.php';

        $aggregator = $this->aggregate(<<<'PHP'
            Schema::create('invoices', function (Blueprint $table) {
                $table->id();
            });
            PHP, file: $createFile);

        $this->assertSame($createFile, $this->table($aggregator, 'invoices')->createdInFile);

        $this->aggregate(<<<'PHP'
            Schema::table('invoices', function (Blueprint $table) {
                $table->string('number');
            });
            PHP, aggregator: $aggregator, file: $alterFile);

        $this->assertSame($createFile, $this->table($aggregator, 'invoices')->createdInFile);

        $this->aggregate(<<<'PHP'
            Schema::rename('invoices', 'billing_invoices');
            PHP, aggregator: $aggregator, file: $renameFile);

        $this->assertSame($createFile, $this->table($aggregator, 'billing_invoices')->createdInFile);

        $this->aggregate(<<<'PHP'
            Schema::table('billing_invoices', function (Blueprint $table) {
                $table->rename('archived_invoices');
            });
            PHP, aggregator: $aggregator, file: $blueprintRenameFile);

        $this->assertSame($createFile, $this->table($aggregator, 'archived_invoices')->createdInFile);
    }

    #[Test]
    public function itEvaluatesTenancyBindingGlobalDeclarationsAndLocalBooleansInBranchesAndShouldRun(): void
    {
        $migration = <<<'PHP'
            $usesTenancy = \Hypervel\Container\Container::getInstance()->bound(\Hypervel\Tenancy\TenancyManager::class);
            $isTenant = $usesTenancy && ! \Hypervel\Container\Container::getInstance()
                ->make(\Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar::class)
                ->declaresGlobal(config('app.notifications_table', 'notifications'));

            Schema::create('notifications', function (Blueprint $table) use ($isTenant): void {
                $table->uuid('id')->primary();

                if ($isTenant) {
                    $table->uuid('tenant_id');
                }
            });
            PHP;

        // 1. Tenancy unbound -> tenant_id is excluded deterministically (short-circuit false && ...).
        $unboundAggregator = $this->withTenancyContainer(false, [], fn (): SchemaAggregator => $this->aggregate($migration));
        $this->assertSame(['id' => ['string', false]], $this->columns($unboundAggregator, 'notifications'));

        // 2. Tenancy bound, table not global -> tenant_id is added deterministically.
        $boundAggregator = $this->withTenancyContainer(true, [], fn (): SchemaAggregator => $this->aggregate($migration));
        $this->assertSame(
            ['id' => ['string', false], 'tenant_id' => ['string', false]],
            $this->columns($boundAggregator, 'notifications'),
        );

        // 3. Tenancy bound, configured table declared global -> tenant_id is omitted deterministically.
        $globalAggregator = $this->withTenancyContainer(
            true,
            ['custom_notifications'],
            fn (): SchemaAggregator => $this->withConfig(
                ['app.notifications_table' => 'custom_notifications'],
                fn (): SchemaAggregator => $this->aggregate($migration),
            ),
        );
        $this->assertSame(['id' => ['string', false]], $this->columns($globalAggregator, 'notifications'));

        // 4. Multi-statement shouldRun() with tenancy bound + declaresGlobal().
        $guardedMembers = <<<'PHP'
            public function shouldRun(): bool
            {
                $usesTenancy = \Hypervel\Container\Container::getInstance()->bound(\Hypervel\Tenancy\TenancyManager::class);
                $isTenant = $usesTenancy && ! \Hypervel\Container\Container::getInstance()
                    ->make(\Hypervel\Tenancy\Database\Graph\TenantTablePolicyRegistrar::class)
                    ->declaresGlobal('audit_events');

                return $isTenant;
            }
            PHP;
        $guardedBody = <<<'PHP'
            Schema::create('audit_events', function (Blueprint $table): void {
                $table->uuid('id')->primary();
            });
            PHP;

        $skippedWhenUnbound = $this->withTenancyContainer(false, [], fn (): SchemaAggregator => $this->aggregate($guardedBody, members: $guardedMembers));
        $this->assertNull($this->columns($skippedWhenUnbound, 'audit_events'));

        $skippedWhenGlobal = $this->withTenancyContainer(true, ['audit_events'], fn (): SchemaAggregator => $this->aggregate($guardedBody, members: $guardedMembers));
        $this->assertNull($this->columns($skippedWhenGlobal, 'audit_events'));

        $ranWhenTenant = $this->withTenancyContainer(true, [], fn (): SchemaAggregator => $this->aggregate($guardedBody, members: $guardedMembers));
        $this->assertSame(['id' => ['string', false]], $this->columns($ranWhenTenant, 'audit_events'));
    }

    #[Test]
    public function itEnforcesClosureCaptureAndSingleAssignmentSafetyForLocalBooleans(): void
    {
        $aggregator = $this->withTenancyContainer(true, [], fn (): SchemaAggregator => $this->aggregate(<<<'PHP'
            $usesTenancy = \Hypervel\Container\Container::getInstance()->bound(\Hypervel\Tenancy\TenancyManager::class);

            // Missing use ($usesTenancy) must NOT read outer variable.
            Schema::create('uncaptured', function (Blueprint $table): void {
                $table->id();
                if ($usesTenancy) {
                    $table->uuid('tenant_id');
                }
            });

            // Reassigned variable is disqualified (merged conservatively).
            $reassigned = true;
            $reassigned = false;
            Schema::create('reassigned', function (Blueprint $table) use ($reassigned): void {
                $table->id();
                if ($reassigned) {
                    $table->uuid('tenant_id');
                }
            });

            // Aliased by reference is disqualified (merged conservatively).
            $aliased = true;
            $alias = &$aliased;
            $alias = false;
            Schema::create('aliased', function (Blueprint $table) use ($aliased): void {
                $table->id();
                if ($aliased) {
                    $table->uuid('tenant_id');
                }
            });

            // Read before assignment is disqualified.
            if ($late) {
                Schema::create('late_branch', function (Blueprint $table): void {
                    $table->id();
                });
            }
            $late = false;

            // Nested $table->after() closure follows closure capture rules.
            Schema::create('after_table', function (Blueprint $table) use ($usesTenancy): void {
                $table->id();
                $table->after('id', function (Blueprint $t) use ($usesTenancy): void {
                    if ($usesTenancy) {
                        $t->uuid('tenant_id');
                    }
                });
                $table->after('id', function (Blueprint $t): void {
                    if ($usesTenancy) {
                        $t->string('uncaptured_after');
                    }
                });
            });

            // Arrow function inherits outer boolean into nested closure capture.
            Schema::withoutForeignKeyConstraints(fn () => Schema::create('arrow_table', function (Blueprint $table) use ($usesTenancy): void {
                $table->id();
                if ($usesTenancy) {
                    $table->uuid('tenant_id');
                }
            }));

            // Unknown container abstract and leading-backslash string literal stay conservative (both branches merged).
            Schema::create('other_bound', function (Blueprint $table): void {
                $table->id();
                if (\Hypervel\Container\Container::getInstance()->bound(\stdClass::class)) {
                    $table->string('extra');
                }
                if (\Hypervel\Container\Container::getInstance()->bound('\Hypervel\Tenancy\TenancyManager')) {
                    $table->string('leading_backslash');
                }
            });
            PHP));

        // Uncaptured, reassigned, and unknown bound() stay conservative (column type null/unknown).
        $idType = 'int<0, max>|numeric-string';
        $this->assertSame(['id' => [$idType, false], 'tenant_id' => [null, true]], $this->columns($aggregator, 'uncaptured'));
        $this->assertSame(['id' => [$idType, false], 'tenant_id' => [null, true]], $this->columns($aggregator, 'reassigned'));
        $this->assertSame(['id' => [$idType, false], 'tenant_id' => [null, true]], $this->columns($aggregator, 'aliased'));
        $this->assertSame(
            ['id' => [$idType, false], 'extra' => [null, true], 'leading_backslash' => [null, true]],
            $this->columns($aggregator, 'other_bound'),
        );
        $this->assertSame(
            ['id' => [$idType, false], 'tenant_id' => ['string', false], 'uncaptured_after' => [null, true]],
            $this->columns($aggregator, 'after_table'),
        );
        $this->assertSame(['id' => [$idType, false], 'tenant_id' => ['string', false]], $this->columns($aggregator, 'arrow_table'));
        $this->assertFalse($this->table($aggregator, 'late_branch')->complete);
    }

    #[Test]
    public function itEvaluatesConfigEnumGuardsInShouldRunAndCapturedBooleans(): void
    {
        $body = <<<'PHP'
            $usesTenancy = \Hypervel\Container\Container::getInstance()->bound(\Hypervel\Tenancy\TenancyManager::class);
            $databaseKeys = $usesTenancy && config()->enum('passport.key_store', \Hypervel\Passport\Enums\KeyStore::class) === \Hypervel\Passport\Enums\KeyStore::Database;

            Schema::create('oauth_keys', function (Blueprint $table) use ($databaseKeys): void {
                $table->id();

                if ($databaseKeys) {
                    $table->uuid('tenant_id');
                }
            });
            PHP;
        $guardedMembers = <<<'PHP'
            public function shouldRun(): bool
            {
                return \Hypervel\Container\Container::getInstance()->bound(\Hypervel\Tenancy\TenancyManager::class)
                    && \Hypervel\Support\Facades\Config::enum('passport.key_store', \Hypervel\Passport\Enums\KeyStore::class, \Hypervel\Passport\Enums\KeyStore::Files) === \Hypervel\Passport\Enums\KeyStore::Database;
            }
            PHP;
        $guardedBody = <<<'PHP'
            Schema::create('oauth_key_pivot', function (Blueprint $table): void {
                $table->uuid('tenant_id');
            });
            Schema::table('oauth_keys', function (Blueprint $table): void {
                $table->string('key_label');
            });
            PHP;

        $idType = 'int<0, max>|numeric-string';

        $this->withTenancyContainer(true, [], function () use ($body, $guardedMembers, $guardedBody, $idType): void {
            $this->withConfig(['passport.key_store' => 'database'], function () use ($body, $guardedMembers, $guardedBody, $idType): void {
                $aggregator = $this->aggregate($body);
                $this->aggregate($guardedBody, members: $guardedMembers, aggregator: $aggregator);
                $this->assertSame(
                    ['id' => [$idType, false], 'tenant_id' => ['string', false], 'key_label' => ['string', false]],
                    $this->columns($aggregator, 'oauth_keys'),
                );
                $this->assertTrue($this->table($aggregator, 'oauth_key_pivot')->complete);
                $this->assertSame(['tenant_id' => ['string', false]], $this->columns($aggregator, 'oauth_key_pivot'));
            });

            $this->withConfig(['passport.key_store' => KeyStore::Files], function () use ($body, $guardedMembers, $guardedBody, $idType): void {
                $aggregator = $this->aggregate($body);
                $this->aggregate($guardedBody, members: $guardedMembers, aggregator: $aggregator);
                $this->assertSame(['id' => [$idType, false]], $this->columns($aggregator, 'oauth_keys'));
                $this->assertNull($this->columns($aggregator, 'oauth_key_pivot'));
            });

            // When the key is omitted, shouldRun() uses its explicit KeyStore::Files default while the defaultless read stays conservative.
            $this->withConfig([], function () use ($body, $guardedMembers, $guardedBody, $idType): void {
                $aggregator = $this->aggregate($body);
                $this->aggregate($guardedBody, members: $guardedMembers, aggregator: $aggregator);
                $this->assertSame(
                    ['id' => [$idType, false], 'tenant_id' => [null, true]],
                    $this->columns($aggregator, 'oauth_keys'),
                );
                $this->assertNull($this->columns($aggregator, 'oauth_key_pivot'));
            });

            // Invalid config value stays conservative rather than guessing a branch.
            $this->withConfig(['passport.key_store' => 'invalid'], function () use ($body, $guardedMembers, $guardedBody, $idType): void {
                $aggregator = $this->aggregate($body);
                $this->aggregate($guardedBody, members: $guardedMembers, aggregator: $aggregator);
                $this->assertSame(
                    ['id' => [$idType, false], 'tenant_id' => [null, true], 'key_label' => [null, true]],
                    $this->columns($aggregator, 'oauth_keys'),
                );
                $this->assertFalse($this->table($aggregator, 'oauth_key_pivot')->complete);
                $this->assertSame(['tenant_id' => ['string', false]], $this->columns($aggregator, 'oauth_key_pivot'));
            });
        });

        // Short-circuits without Tenancy even if the config key is invalid.
        $this->withTenancyContainer(false, [], function () use ($body, $guardedMembers, $guardedBody, $idType): void {
            $this->withConfig(['passport.key_store' => 'invalid'], function () use ($body, $guardedMembers, $guardedBody, $idType): void {
                $aggregator = $this->aggregate($body);
                $this->aggregate($guardedBody, members: $guardedMembers, aggregator: $aggregator);
                $this->assertSame(['id' => [$idType, false]], $this->columns($aggregator, 'oauth_keys'));
                $this->assertNull($this->columns($aggregator, 'oauth_key_pivot'));
            });
        });
    }

    #[Test]
    public function itEvaluatesConditionalPennantAndSaloonMigrationsAndTracksConfigCacheInputs(): void
    {
        $pennantSource = (string) file_get_contents(dirname(__DIR__, 3) . '/src/pennant/database/migrations/2022_11_01_000001_create_features_table.php');
        $saloonSource = str_replace(
            '{{table}}',
            'oauth_accounts',
            (string) file_get_contents(dirname(__DIR__, 3) . '/src/saloon/src/Console/Commands/stubs/oauth-accounts.stub'),
        );

        $this->withTenancyBlueprintMacros(function (callable $runSources) use ($pennantSource, $saloonSource): void {
            $defaultConnection = config('database.default');
            $driver = (new ConnectionConfigResolver([]))->connection($defaultConnection)?->driver;
            $intId = in_array($driver, ['mysql', 'mariadb'], true) ? 'int<0, max>|numeric-string' : 'int';

            // Pennant without Tenancy -> stock incrementing ID, no tenant_id (also exercises empty-string connection).
            $this->withConfig(['pennant.stores.database.connection' => ''], function () use ($runSources, $pennantSource, $defaultConnection, $intId): void {
                $unboundPennant = $this->withTenancyContainer(false, [], static fn (): SchemaAggregator => $runSources([$pennantSource]));
                $unboundColumns = $this->columns($unboundPennant, 'features', $defaultConnection);
                $this->assertNotNull($unboundColumns);
                $this->assertSame([$intId, false], $unboundColumns['id']);
                $this->assertArrayNotHasKey('tenant_id', $unboundColumns);
            });

            // Pennant with explicit named connection routes the table to that connection.
            $this->withConfig(['pennant.stores.database.connection' => 'sqlite'], function () use ($runSources, $pennantSource): void {
                $sqlitePennant = $this->withTenancyContainer(false, [], static fn (): SchemaAggregator => $runSources([$pennantSource]));
                $sqliteColumns = $this->columns($sqlitePennant, 'features', 'sqlite');
                $this->assertNotNull($sqliteColumns);
                $this->assertSame(['int', false], $sqliteColumns['id']);
            });

            // Pennant with Tenancy enabled -> resolves layout offline through Pennant's TenancyIntegration.
            $this->withTenancyContainer(true, [], function () use ($runSources, $pennantSource, $defaultConnection, $intId): void {
                // Default partitioned store -> UUID primary key and tenant_id.
                $this->withConfig(['pennant.stores' => ['database' => ['driver' => 'database', 'table' => 'features']]], function () use ($runSources, $pennantSource, $defaultConnection): void {
                    $resolver = null;
                    $aggregator = $runSources([$pennantSource], $resolver);
                    $columns = $this->columns($aggregator, 'features', $defaultConnection);
                    $this->assertNotNull($columns);
                    $this->assertSame(['string', false], $columns['id']);
                    $this->assertSame(['string', false], $columns['tenant_id']);
                    $this->assertArrayHasKey('pennant.stores.database.connection', $resolver->getConfiguredNames());
                    $this->assertSame(
                        ['table' => 'features', 'connection' => $defaultConnection, 'result' => true],
                        $resolver->getPennantTableLayouts()["features\0{$defaultConnection}"] ?? null,
                    );
                });

                // Unpartitioned default store on 'features' selects the stock non-tenant schema.
                $this->withConfig(['pennant.stores' => ['database' => ['driver' => 'database', 'table' => 'features', 'partitioned' => false]]], function () use ($runSources, $pennantSource, $defaultConnection, $intId): void {
                    $aggregator = $runSources([$pennantSource]);
                    $columns = $this->columns($aggregator, 'features', $defaultConnection);
                    $this->assertNotNull($columns);
                    $this->assertSame([$intId, false], $columns['id']);
                    $this->assertArrayNotHasKey('tenant_id', $columns);
                });

                // Renamed default store + central global store on 'features' selects the global schema.
                $this->withConfig([
                    'pennant.stores' => [
                        'database' => ['driver' => 'database', 'table' => 'tenant_flags', 'partitioned' => true],
                        'central' => ['driver' => 'database', 'connection' => null, 'table' => 'features', 'partitioned' => false],
                    ],
                ], function () use ($runSources, $pennantSource, $defaultConnection, $intId): void {
                    $aggregator = $runSources([$pennantSource]);
                    $columns = $this->columns($aggregator, 'features', $defaultConnection);
                    $this->assertNotNull($columns);
                    $this->assertSame([$intId, false], $columns['id']);
                    $this->assertArrayNotHasKey('tenant_id', $columns);
                });

                // External migration target builds global schema on that external connection without tenant_id,
                // while omitted or literal-null targetConnection arguments still inspect the tenant default connection.
                $this->withConfig([
                    'database.connections.external_pennant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
                    'pennant.stores' => [
                        'database' => ['driver' => 'database', 'connection' => 'external_pennant', 'table' => 'external_flags', 'partitioned' => false],
                        'external_features' => ['driver' => 'database', 'connection' => 'external_pennant', 'table' => 'features', 'partitioned' => false],
                    ],
                ], function () use ($runSources, $pennantSource): void {
                    $aggregator = $runSources([$pennantSource]);
                    $columns = $this->columns($aggregator, 'features', 'external_pennant');
                    $this->assertNotNull($columns);
                    $this->assertSame(['int', false], $columns['id']);
                    $this->assertArrayNotHasKey('tenant_id', $columns);

                    $defaultArgLayoutMigration = <<<'PHP'
                        <?php

                        use Hypervel\Container\Container;
                        use Hypervel\Database\Migrations\Migration;
                        use Hypervel\Database\Schema\Blueprint;
                        use Hypervel\Pennant\Integrations\Tenancy\TenancyIntegration;
                        use Hypervel\Support\Facades\Schema;

                        return new class extends Migration {
                            protected $connection = 'external_pennant';

                            public function up(): void
                            {
                                $omittedArg = Container::getInstance()
                                    ->make(TenancyIntegration::class)
                                    ->usesTenantTableLayout('features');
                                $nullArg = Container::getInstance()
                                    ->make(TenancyIntegration::class)
                                    ->usesTenantTableLayout('features', null);

                                Schema::create('layout_probe', function (Blueprint $table) use ($omittedArg, $nullArg): void {
                                    $table->id();

                                    if ($omittedArg) {
                                        $table->string('omitted_arg_is_tenant');
                                    }

                                    if ($nullArg) {
                                        $table->string('null_arg_is_tenant');
                                    }
                                });
                            }
                        };
                        PHP;

                    $probeAggregator = $runSources([$defaultArgLayoutMigration]);
                    $probeColumns = $this->columns($probeAggregator, 'layout_probe', 'external_pennant');
                    $this->assertNotNull($probeColumns);
                    $this->assertSame(['string', false], $probeColumns['omitted_arg_is_tenant']);
                    $this->assertSame(['string', false], $probeColumns['null_arg_is_tenant']);
                });

                // Conflicting partitioned and unpartitioned stores on the tenant table join both layouts conservatively offline.
                $this->withConfig([
                    'pennant.stores' => [
                        'database' => ['driver' => 'database', 'table' => 'features', 'partitioned' => true],
                        'conflicting_global' => ['driver' => 'database', 'table' => 'features', 'partitioned' => false],
                    ],
                ], function () use ($runSources, $pennantSource, $defaultConnection): void {
                    $resolver = null;
                    $aggregator = $runSources([$pennantSource], $resolver);
                    $columns = $this->columns($aggregator, 'features', $defaultConnection);
                    $this->assertNotNull($columns);
                    $this->assertSame([null, true], $columns['id']);
                    $this->assertSame([null, true], $columns['tenant_id']);
                    $this->assertSame(['string', false], $columns['value']);
                    $this->assertSame(
                        ['table' => 'features', 'connection' => $defaultConnection, 'result' => null],
                        $resolver->getPennantTableLayouts()["features\0{$defaultConnection}"] ?? null,
                    );
                });

                // Stock pooled tenant default routing migrations to a direct port (6432 -> 5432) infers tenant vs direct-global layouts offline.
                $this->withConfig([
                    'database.default' => 'pgsql-pooled',
                    'database.connections.pgsql-pooled' => [
                        'driver' => 'pgsql',
                        'host' => '127.0.0.1',
                        'port' => 6432,
                        'database' => 'app',
                        'prefix' => '',
                        'migrations_connection' => 'pgsql',
                    ],
                    'database.connections.pgsql' => [
                        'driver' => 'pgsql',
                        'host' => '127.0.0.1',
                        'port' => 5432,
                        'database' => 'app',
                        'prefix' => '',
                    ],
                    'pennant.stores' => [
                        'database' => ['driver' => 'database', 'table' => 'features'],
                    ],
                ], function () use ($runSources, $pennantSource): void {
                    $aggregator = $runSources([$pennantSource]);
                    $columns = $this->columns($aggregator, 'features', 'pgsql');
                    $this->assertNotNull($columns);
                    $this->assertSame(['string', false], $columns['id']);
                    $this->assertSame(['string', false], $columns['tenant_id']);

                    $this->withConfig([
                        'pennant.stores' => [
                            'database' => ['driver' => 'database', 'connection' => 'pgsql', 'table' => 'features', 'partitioned' => false],
                        ],
                    ], function () use ($runSources, $pennantSource): void {
                        $globalAggregator = $runSources([$pennantSource]);
                        $globalColumns = $this->columns($globalAggregator, 'features', 'pgsql');
                        $this->assertNotNull($globalColumns);
                        $this->assertSame(['int', false], $globalColumns['id']);
                        $this->assertArrayNotHasKey('tenant_id', $globalColumns);
                    });

                    // An explicit ::write route preserves the pooled connection's own prefix and base name rather than redirecting to migrations_connection.
                    $this->withConfig([
                        'database.connections.pgsql-pooled.prefix' => 'app_',
                        'pennant.stores' => [
                            'database' => ['driver' => 'database', 'connection' => 'pgsql-pooled::write', 'table' => 'features'],
                        ],
                    ], function () use ($runSources, $pennantSource): void {
                        $writeResolver = null;
                        $writeAggregator = $runSources([$pennantSource], $writeResolver);
                        $writeColumns = $this->columns($writeAggregator, 'features', 'pgsql-pooled');
                        $this->assertNotNull($writeColumns);
                        $this->assertSame(['string', false], $writeColumns['id']);
                        $this->assertSame(['string', false], $writeColumns['tenant_id']);
                        $this->assertNull($this->columns($writeAggregator, 'features', 'pgsql'));
                        $this->assertSame(
                            ['table' => 'features', 'connection' => 'pgsql-pooled', 'result' => true],
                            $writeResolver->getPennantTableLayouts()["features\0pgsql-pooled"] ?? null,
                        );
                    });
                });
            });

            // Saloon conditional stub without vs with Tenancy.
            $unboundSaloon = $this->withTenancyContainer(false, [], static fn (): SchemaAggregator => $runSources([$saloonSource]));
            $unboundSaloonCols = $this->columns($unboundSaloon, 'oauth_accounts', $defaultConnection);
            $this->assertNotNull($unboundSaloonCols);
            $this->assertArrayNotHasKey('tenant_id', $unboundSaloonCols);
            $this->assertSame(['string', false], $unboundSaloonCols['owner_type']);

            $boundSaloon = $this->withTenancyContainer(true, [], static fn (): SchemaAggregator => $runSources([$saloonSource]));
            $boundSaloonCols = $this->columns($boundSaloon, 'oauth_accounts', $defaultConnection);
            $this->assertNotNull($boundSaloonCols);
            $this->assertSame(['string', false], $boundSaloonCols['tenant_id']);
            $this->assertSame(['string', false], $boundSaloonCols['owner_type']);
            $this->assertArrayHasKey('owner_id', $boundSaloonCols);
        });
    }

    #[Test]
    public function itEvaluatesPermissionMigrationsAndStaysConservativeOnMutatedConnectionOrConfigVars(): void
    {
        $permissionSource = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/permission/database/migrations/2025_07_02_000000_create_permission_tables.php',
        );
        $teamsUpgradeSource = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/permission/database/migrations/add_teams_fields.php.stub',
        );
        $unrelatedTableSource = <<<'PHP'
            <?php

            use Hypervel\Database\Migrations\Migration;
            use Hypervel\Database\Schema\Blueprint;
            use Hypervel\Support\Facades\Schema;

            return new class extends Migration {
                public function up(): void
                {
                    Schema::create('unrelated_items', function (Blueprint $table): void {
                        $table->id();
                        $table->string('title');
                    });
                }
            };
            PHP;

        $this->withTenancyBlueprintMacros(function (callable $runSources, Parser $parser) use ($permissionSource, $teamsUpgradeSource, $unrelatedTableSource): void {
            $defaultConnection = config('database.default');
            $driver = (new ConnectionConfigResolver([]))->connection($defaultConnection)?->driver;
            $intId = in_array($driver, ['mysql', 'mariadb'], true) ? 'int<0, max>|numeric-string' : 'int';
            $permissionDefaults = require dirname(__DIR__, 3) . '/src/permission/config/permission.php';

            // Stock non-tenant Permission migration preserves unrelated table facts.
            $this->withConfig(['permission' => $permissionDefaults], function () use ($runSources, $unrelatedTableSource, $permissionSource, $defaultConnection, $intId): void {
                $aggregator = $this->withTenancyContainer(false, [], static fn (): SchemaAggregator => $runSources([$unrelatedTableSource, $permissionSource]));

                $roles = $this->columns($aggregator, 'roles', $defaultConnection);
                $this->assertNotNull($roles);
                $this->assertSame([$intId, false], $roles['id']);
                $this->assertArrayNotHasKey('tenant_id', $roles);

                $modelHasRoles = $this->columns($aggregator, 'model_has_roles', $defaultConnection);
                $this->assertNotNull($modelHasRoles);
                $this->assertArrayHasKey('role_id', $modelHasRoles);
                $this->assertArrayHasKey('model_id', $modelHasRoles);

                $unrelated = $this->columns($aggregator, 'unrelated_items', $defaultConnection);
                $this->assertNotNull($unrelated);
                $this->assertSame(['string', false], $unrelated['title']);
            });

            // Tenant Permission migration with renamed table and custom column names tracks config inputs.
            $customPermission = $permissionDefaults;
            $customPermission['teams'] = true;
            $customPermission['table_names']['roles'] = 'custom_roles';
            $customPermission['column_names']['role_pivot_key'] = 'custom_role_id';
            $customPermission['column_names']['model_morph_key'] = 'subject_id';
            $customPermission['column_names']['team_foreign_key'] = 'org_id';

            $this->withConfig(['permission' => $customPermission], function () use ($runSources, $unrelatedTableSource, $permissionSource, $defaultConnection, $intId): void {
                $resolver = null;
                $aggregator = $this->withTenancyContainer(true, [], static function () use ($runSources, $unrelatedTableSource, $permissionSource, &$resolver): SchemaAggregator {
                    return $runSources([$unrelatedTableSource, $permissionSource], $resolver);
                });

                $roles = $this->columns($aggregator, 'custom_roles', $defaultConnection);
                $this->assertNotNull($roles);
                $this->assertSame(['string', false], $roles['id']);
                $this->assertSame(['string', false], $roles['tenant_id']);
                $this->assertSame([$intId, true], $roles['org_id']);

                $modelHasRoles = $this->columns($aggregator, 'model_has_roles', $defaultConnection);
                $this->assertNotNull($modelHasRoles);
                $this->assertSame(['string', false], $modelHasRoles['tenant_id']);
                $this->assertSame(['string', false], $modelHasRoles['custom_role_id']);
                $this->assertArrayHasKey('subject_id', $modelHasRoles);
                $this->assertArrayHasKey('org_id', $modelHasRoles);

                $unrelated = $this->columns($aggregator, 'unrelated_items', $defaultConnection);
                $this->assertNotNull($unrelated);
                $this->assertSame(['string', false], $unrelated['title']);

                $configuredNames = $resolver->getConfiguredNames();
                $this->assertArrayHasKey('permission.table_names.roles', $configuredNames);
                $this->assertArrayHasKey('permission.column_names.role_pivot_key', $configuredNames);
                $this->assertArrayHasKey('permission.column_names.model_morph_key', $configuredNames);
                $this->assertArrayHasKey('permission.column_names.team_foreign_key', $configuredNames);
            });

            // Teams upgrade stub adds team_id directly to an existing non-team tenant baseline.
            $this->withConfig(['permission' => $permissionDefaults], function () use ($runSources, $parser, $permissionSource, $teamsUpgradeSource, $defaultConnection, $intId): void {
                $this->withTenancyContainer(true, [], function () use ($runSources, $parser, $permissionSource, $teamsUpgradeSource, $defaultConnection, $intId): void {
                    $aggregator = $runSources([$permissionSource]);
                    $this->assertArrayNotHasKey('team_id', $this->columns($aggregator, 'roles', $defaultConnection));
                    $this->assertArrayNotHasKey('team_id', $this->columns($aggregator, 'model_has_roles', $defaultConnection));
                    $this->assertArrayNotHasKey('team_id', $this->columns($aggregator, 'model_has_permissions', $defaultConnection));

                    $this->withConfig(['permission.teams' => true], static function () use ($aggregator, $parser, $teamsUpgradeSource): void {
                        $aggregator->addStatements($parser->parseString($teamsUpgradeSource));
                    });

                    $roles = $this->columns($aggregator, 'roles', $defaultConnection);
                    $this->assertNotNull($roles);
                    $this->assertSame([$intId, true], $roles['team_id']);
                    $this->assertSame(['string', false], $roles['tenant_id']);
                    $this->assertSame([$intId, false], $this->columns($aggregator, 'model_has_roles', $defaultConnection)['team_id']);
                    $this->assertSame([$intId, false], $this->columns($aggregator, 'model_has_permissions', $defaultConnection)['team_id']);
                });
            });

            // Mutated local variables in getConnection() invalidate existing facts across connections.
            $seedConnectionsSource = <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;
                use Hypervel\Database\Schema\Blueprint;
                use Hypervel\Support\Facades\Schema;

                return new class extends Migration {
                    public function up(): void
                    {
                        Schema::connection('sqlite')->create('seeded_sqlite_items', function (Blueprint $table): void {
                            $table->id();
                        });
                        Schema::connection('mysql')->create('seeded_mysql_items', function (Blueprint $table): void {
                            $table->id();
                        });
                    }
                };
                PHP;

            $mutatedConnectionGetter = <<<'PHP'
                <?php

                use Hypervel\Database\Migrations\Migration;
                use Hypervel\Database\Schema\Blueprint;
                use Hypervel\Support\Facades\Schema;

                return new class extends Migration {
                    public function getConnection(): ?string
                    {
                        $connection = 'sqlite';
                        $other = $connection = 'mysql';

                        return $connection;
                    }

                    public function up(): void
                    {
                        Schema::create('mutated_conn_table', function (Blueprint $table): void {
                            $table->id();
                        });
                    }
                };
                PHP;

            $mutatedAggregator = $runSources([$seedConnectionsSource, $mutatedConnectionGetter]);
            $this->assertFalse($this->schema($mutatedAggregator, 'sqlite')->complete);
            $this->assertFalse($this->schema($mutatedAggregator, 'mysql')->complete);
            $this->assertNull($this->columns($mutatedAggregator, 'seeded_sqlite_items', 'sqlite'));
            $this->assertNull($this->columns($mutatedAggregator, 'seeded_mysql_items', 'mysql'));
            $this->assertNull($this->columns($mutatedAggregator, 'mutated_conn_table', 'sqlite'));
            $this->assertNull($this->columns($mutatedAggregator, 'mutated_conn_table', 'mysql'));

            $wrapUp = static fn (string $body): string => sprintf(
                <<<'PHP'
                    <?php
                    use Hypervel\Database\Migrations\Migration;
                    use Hypervel\Database\Schema\Blueprint;
                    use Hypervel\Support\Facades\Schema;
                    return new class extends Migration {
                        public function up(): void {
                            %s
                        }
                    };
                    PHP,
                $body,
            );

            $conservativeConfigCases = [
                'direct element mutation' => [
                    "\$tables = config()->array('permission.table_names'); \$tables['roles'] = 'mutated_roles'; Schema::create(\$tables['roles'], function (Blueprint \$table): void { \$table->id(); });",
                    ['roles', 'mutated_roles'],
                ],
                'destructuring assignment mutation' => [
                    "\$tables = config()->array('permission.table_names'); [\$tables['roles']] = ['destructured_roles']; Schema::create(\$tables['roles'], function (Blueprint \$table): void { \$table->id(); });",
                    ['roles', 'destructured_roles'],
                ],
                'non-empty array default on missing config key' => [
                    "\$tables = config()->array('missing.table_names', ['roles' => 'custom_roles']); \$roleTable = \$tables['roles'] ?? 'roles'; Schema::create(\$roleTable, function (Blueprint \$table): void { \$table->id(); });",
                    ['roles', 'custom_roles'],
                ],
                'dotted literal subscript' => [
                    "\$tables = config()->array('permission'); Schema::create(\$tables['table_names.roles'], function (Blueprint \$table): void { \$table->id(); });",
                    ['roles'],
                ],
            ];

            $this->withConfig(['permission' => $permissionDefaults], function () use ($runSources, $unrelatedTableSource, $wrapUp, $conservativeConfigCases, $defaultConnection): void {
                foreach ($conservativeConfigCases as $label => [$body, $tables]) {
                    $aggregator = $runSources([$unrelatedTableSource, $wrapUp($body)]);
                    $this->assertFalse($this->schema($aggregator, $defaultConnection)->complete, "Expected incomplete schema for [{$label}].");
                    $this->assertNull($this->columns($aggregator, 'unrelated_items', $defaultConnection), "Expected seeded table to become unknown for [{$label}].");

                    foreach ($tables as $table) {
                        $this->assertNull($this->columns($aggregator, $table, $defaultConnection), "Expected conservative result for [{$label}] on [{$table}].");
                    }
                }

                // A nested closure parameter sharing an outer tracked variable name must stay unknown in opaque fallbacks.
                $opaqueNestedDrop = $wrapUp(<<<'PHP'
                    $tables = config()->array('permission.table_names');
                    $table = $tables['roles'];
                    array_map(static fn (string $table) => Schema::dropIfExists($table), ['unrelated_items']);
                    PHP);
                $nestedAggregator = $runSources([$unrelatedTableSource, $wrapUp("Schema::create('roles', function (Blueprint \$table): void { \$table->id(); });"), $opaqueNestedDrop]);
                $this->assertFalse($this->schema($nestedAggregator, $defaultConnection)->complete);
                $this->assertNull($this->columns($nestedAggregator, 'unrelated_items', $defaultConnection));
                $this->assertNull($this->columns($nestedAggregator, 'roles', $defaultConnection));

                // Tracked config variables resolve across renameColumn, dropColumn, morphs, dropMorphs, foreignIdFor, dropForeignIdFor, and Schema::rename.
                $siblingHelpersSeed = $wrapUp(<<<'PHP'
                    Schema::create('roles', function (Blueprint $table): void {
                        $table->id();
                        $table->unsignedBigInteger('team_id');
                        $table->unsignedBigInteger('model_id');
                        $table->uuid('legacy_owner_id');
                        $table->morphs('legacy');
                    });
                    Schema::create('permissions', function (Blueprint $table): void {
                        $table->id();
                        $table->string('name');
                    });
                    PHP);
                $siblingHelpersAlter = $wrapUp(<<<'PHP'
                    $tables = config()->array('permission.table_names');
                    $columns = config()->array('permission.column_names');
                    $subjectMorph = $columns['role_pivot_key'] ?? 'subject';
                    $legacyMorph = $columns['permission_pivot_key'] ?? 'legacy';
                    $addedForeign = $columns['role_pivot_key'] ?? 'owner_tenant_id';
                    $droppedForeign = $columns['permission_pivot_key'] ?? 'legacy_owner_id';

                    Schema::table($tables['roles'], function (Blueprint $table) use ($columns, $subjectMorph, $legacyMorph, $addedForeign, $droppedForeign): void {
                        $table->renameColumn($columns['team_foreign_key'], 'organization_id');
                        $table->dropColumn($columns['model_morph_key']);
                        $table->morphs($subjectMorph);
                        $table->dropMorphs($legacyMorph);
                        $table->foreignIdFor(\Hypervel\Tenancy\Models\Tenant::class, $addedForeign);
                        $table->dropForeignIdFor(\Hypervel\Tenancy\Models\Tenant::class, $droppedForeign);
                    });

                    Schema::rename($tables['permissions'], 'renamed_permissions');
                    PHP);
                $siblingAggregator = $runSources([$siblingHelpersSeed, $siblingHelpersAlter]);
                $this->assertTrue($this->schema($siblingAggregator, $defaultConnection)->complete);
                $alteredRoles = $this->columns($siblingAggregator, 'roles', $defaultConnection);
                $this->assertNotNull($alteredRoles);
                $this->assertTrue($this->table($siblingAggregator, 'roles', $defaultConnection)->complete);
                $this->assertArrayNotHasKey('team_id', $alteredRoles);
                $this->assertArrayNotHasKey('model_id', $alteredRoles);
                $this->assertArrayNotHasKey('legacy_owner_id', $alteredRoles);
                $this->assertArrayNotHasKey('legacy_id', $alteredRoles);
                $this->assertArrayNotHasKey('legacy_type', $alteredRoles);
                $this->assertArrayHasKey('organization_id', $alteredRoles);
                $this->assertArrayHasKey('subject_id', $alteredRoles);
                $this->assertArrayHasKey('subject_type', $alteredRoles);
                $this->assertSame(['string', false], $alteredRoles['owner_tenant_id']);
                $this->assertNull($this->columns($siblingAggregator, 'permissions', $defaultConnection));
                $renamedPermissions = $this->columns($siblingAggregator, 'renamed_permissions', $defaultConnection);
                $this->assertNotNull($renamedPermissions);
                $this->assertSame(['string', false], $renamedPermissions['name']);
            });
        });
    }

    #[Test]
    public function itAggregatesAiConditionalMigrationForBothTenancyModes(): void
    {
        $aiSource = (string) file_get_contents(dirname(__DIR__, 3) . '/src/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php');

        $this->withTenancyBlueprintMacros(function (callable $runSources) use ($aiSource): void {
            $defaultConnection = config()->string('database.default');
            $driver = (new ConnectionConfigResolver([]))->connection($defaultConnection)?->driver;
            $intId = in_array($driver, ['mysql', 'mariadb'], true) ? 'int<0, max>|numeric-string' : 'int';

            // Stock AI without Tenancy: no tenant_id column, participant_id follows morph key type.
            $stock = $this->withTenancyContainer(false, [], static fn (): SchemaAggregator => $runSources([$aiSource]));
            $stockConversations = $this->columns($stock, 'agent_conversations', $defaultConnection);
            $stockMessages = $this->columns($stock, 'agent_conversation_messages', $defaultConnection);
            $this->assertNotNull($stockConversations);
            $this->assertNotNull($stockMessages);
            $this->assertTrue($this->table($stock, 'agent_conversations', $defaultConnection)->complete);
            $this->assertTrue($this->table($stock, 'agent_conversation_messages', $defaultConnection)->complete);
            $this->assertArrayNotHasKey('tenant_id', $stockConversations);
            $this->assertArrayNotHasKey('tenant_id', $stockMessages);
            $this->assertSame(['string', false], $stockConversations['id']);
            $this->assertSame([$intId, true], $stockConversations['participant_id']);
            $this->assertSame([$intId, true], $stockMessages['participant_id']);

            // AI with Tenancy bound and custom table names: adds non-null string tenant_id on both tables.
            $this->withConfig([
                'ai.conversations.tables.conversations' => 'custom_conversations',
                'ai.conversations.tables.messages' => 'custom_messages',
            ], function () use ($runSources, $aiSource, $defaultConnection): void {
                $resolver = null;
                $tenant = $this->withTenancyContainer(true, [], static function () use ($runSources, $aiSource, &$resolver): SchemaAggregator {
                    return $runSources([$aiSource], $resolver);
                });
                $tenantConversations = $this->columns($tenant, 'custom_conversations', $defaultConnection);
                $tenantMessages = $this->columns($tenant, 'custom_messages', $defaultConnection);
                $this->assertNotNull($tenantConversations);
                $this->assertNotNull($tenantMessages);
                $this->assertTrue($this->table($tenant, 'custom_conversations', $defaultConnection)->complete);
                $this->assertTrue($this->table($tenant, 'custom_messages', $defaultConnection)->complete);
                $this->assertSame(['string', false], $tenantConversations['tenant_id']);
                $this->assertSame(['string', false], $tenantMessages['tenant_id']);
                $this->assertArrayHasKey('ai.conversations.tables.conversations', $resolver->getConfiguredNames());
                $this->assertArrayHasKey('ai.conversations.tables.messages', $resolver->getConfiguredNames());
            });
        });
    }

    #[Test]
    public function itAggregatesNotificationsAndActivityLogConditionalMigrationsForAllTenancyModes(): void
    {
        $notificationsSource = str_replace(
            '{{table}}',
            'notifications',
            (string) file_get_contents(dirname(__DIR__, 3) . '/src/notifications/src/Console/stubs/notifications.stub'),
        );
        $activityLogSource = (string) file_get_contents(dirname(__DIR__, 3) . '/src/activity-log/database/publish/2026_08_04_000000_create_activity_log_table.php');

        $this->withTenancyBlueprintMacros(function (callable $runSources) use ($notificationsSource, $activityLogSource): void {
            $defaultConnection = config()->string('database.default');
            $driver = (new ConnectionConfigResolver([]))->connection($defaultConnection)?->driver;
            $intId = in_array($driver, ['mysql', 'mariadb'], true) ? 'int<0, max>|numeric-string' : 'int';

            // 1. Tenancy disabled: both migrations take their stock non-tenant schemas.
            $disabled = $this->withTenancyContainer(false, [], static fn (): SchemaAggregator => $runSources([$notificationsSource, $activityLogSource]));
            $disabledNotifications = $this->columns($disabled, 'notifications', $defaultConnection);
            $disabledActivity = $this->columns($disabled, 'activity_log', $defaultConnection);
            $this->assertNotNull($disabledNotifications);
            $this->assertNotNull($disabledActivity);
            $this->assertTrue($this->table($disabled, 'notifications', $defaultConnection)->complete);
            $this->assertTrue($this->table($disabled, 'activity_log', $defaultConnection)->complete);
            $this->assertArrayNotHasKey('tenant_id', $disabledNotifications);
            $this->assertSame([$intId, false], $disabledNotifications['notifiable_id']);
            $this->assertArrayNotHasKey('tenant_id', $disabledActivity);
            $this->assertSame([$intId, false], $disabledActivity['id']);

            // 2. Tenancy enabled (default non-global): both add non-null string tenant_id, activity_log uses UUID string id.
            $tenant = $this->withTenancyContainer(true, [], static fn (): SchemaAggregator => $runSources([$notificationsSource, $activityLogSource]));
            $tenantNotifications = $this->columns($tenant, 'notifications', $defaultConnection);
            $tenantActivity = $this->columns($tenant, 'activity_log', $defaultConnection);
            $this->assertNotNull($tenantNotifications);
            $this->assertNotNull($tenantActivity);
            $this->assertTrue($this->table($tenant, 'notifications', $defaultConnection)->complete);
            $this->assertTrue($this->table($tenant, 'activity_log', $defaultConnection)->complete);
            $this->assertSame(['string', false], $tenantNotifications['tenant_id']);
            $this->assertSame([$intId, false], $tenantNotifications['notifiable_id']);
            $this->assertSame(['string', false], $tenantActivity['tenant_id']);
            $this->assertSame(['string', false], $tenantActivity['id']);

            // 3. Tenancy enabled with explicit global opt-out: both revert cleanly to stock schemas.
            $global = $this->withTenancyContainer(
                true,
                ['notifications', 'activity_log'],
                static fn (): SchemaAggregator => $runSources([$notificationsSource, $activityLogSource]),
            );
            $globalNotifications = $this->columns($global, 'notifications', $defaultConnection);
            $globalActivity = $this->columns($global, 'activity_log', $defaultConnection);
            $this->assertNotNull($globalNotifications);
            $this->assertNotNull($globalActivity);
            $this->assertTrue($this->table($global, 'notifications', $defaultConnection)->complete);
            $this->assertTrue($this->table($global, 'activity_log', $defaultConnection)->complete);
            $this->assertArrayNotHasKey('tenant_id', $globalNotifications);
            $this->assertArrayNotHasKey('tenant_id', $globalActivity);
            $this->assertSame([$intId, false], $globalActivity['id']);
        });
    }

    /**
     * Register Tenancy Blueprint macros temporarily and invoke a callback with a source runner and parser.
     *
     * @param callable(callable(list<string>, ?ConnectionConfigResolver=): SchemaAggregator, Parser): void $callback
     */
    private function withTenancyBlueprintMacros(callable $callback): void
    {
        $macrosProperty = new ReflectionProperty(Blueprint::class, 'macros');
        $originalMacros = $macrosProperty->getValue(null);

        try {
            TenancyBlueprints::register();
            $parser = $this->getParser();
            $extensions = Double::for(PHPStanContainer::class)->strict();
            $extensions->allows('getServicesByTag')->with(BlueprintMacroExtension::TAG)->returns([new TenancyBlueprintMacros]);
            $blueprintMacros = $this->createMigrationHelper(extensions: $extensions)->getBlueprintMacros();

            $runSources = function (array $sources, ?ConnectionConfigResolver &$resolver = null) use ($parser, $blueprintMacros): SchemaAggregator {
                $resolver = new ConnectionConfigResolver([]);
                $aggregator = new SchemaAggregator(
                    $this->createReflectionProvider(),
                    self::getContainer()->getByType(InitializerExprTypeResolver::class),
                    $resolver,
                    $parser,
                    $blueprintMacros,
                );

                foreach ($sources as $source) {
                    $aggregator->addStatements($parser->parseString($source));
                }

                return $aggregator;
            };

            $callback($runSources, $parser);
        } finally {
            $macrosProperty->setValue(null, $originalMacros);
        }
    }

    /**
     * Run a callback with TenancyManager and TenantTablePolicyRegistrar temporarily bound or unbound.
     *
     * @template TReturn
     * @param list<string> $globalTables
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    private function withTenancyContainer(bool $bound, array $globalTables, callable $callback): mixed
    {
        $container = Container::getInstance();
        $keys = [
            TenancyManager::class,
            TenantTablePolicyRegistrar::class,
            FeatureManager::class,
            PennantTenancyIntegration::class,
        ];
        $previous = [];

        foreach ($keys as $key) {
            if ($container->bound($key)) {
                $previous[$key] = $container->make($key);
            }
        }

        try {
            return $this->withConfig([
                'tenancy.schema.global_tables' => $globalTables,
            ], static function () use ($container, $bound, $keys, $callback): mixed {
                foreach ($keys as $key) {
                    $container->forgetInstance($key);
                }

                if ($bound) {
                    $tenancyManager = Double::for(TenancyManager::class)->strict();
                    $config = $container->make('config');

                    $container->instance(TenancyManager::class, $tenancyManager);
                    $container->instance(TenantTablePolicyRegistrar::class, new TenantTablePolicyRegistrar($config));
                }

                return $callback();
            });
        } finally {
            foreach ($keys as $key) {
                $container->forgetInstance($key);

                if (array_key_exists($key, $previous)) {
                    $container->instance($key, $previous[$key]);
                }
            }
        }
    }

    /** @return string[] */
    public static function getAdditionalConfigFiles(): array
    {
        return [dirname(__DIR__) . '/phpstan-tests.neon', dirname(__DIR__) . '/Fixtures/SchemaAggregator/extension.neon'];
    }

    /**
     * Apply a migration with the given up() body, connection property and optionally other members, to the aggregator.
     */
    private function aggregate(string $body, ?string $connection = 'mysql', ?SchemaAggregator $aggregator = null, string $members = '', ?string $file = null): SchemaAggregator
    {
        $property = $connection === null ? 'null' : "'{$connection}'";

        return $this->apply(<<<PHP
            return new class extends Migration
            {
                protected \$connection = {$property};

                public function up(): void
                {
            {$body}
                }

            {$members}
            };
            PHP, $aggregator, file: $file);
    }

    /**
     * Apply a migration file's statements, in the fixture namespace with its imports, to the aggregator.
     */
    private function apply(string $statements, ?SchemaAggregator $aggregator = null, ?ConnectionConfigResolver $resolver = null, ?string $file = null): SchemaAggregator
    {
        /** @var Parser $parser */
        $parser = self::getContainer()->getService('currentPhpVersionSimpleDirectParser');

        $aggregator ??= new SchemaAggregator(
            $this->createReflectionProvider(),
            self::getContainer()->getByType(InitializerExprTypeResolver::class),
            $resolver ?? self::getContainer()->getByType(ConnectionConfigResolver::class),
            $parser,
            $this->createMigrationHelper()->getBlueprintMacros(),
        );

        $aggregator->addStatements($parser->parseString(<<<PHP
            <?php

            namespace Hypervel\\Tests\\PHPStan\\Fixtures\\SchemaAggregator;

            use Hypervel\\Database\\Migrations\\Migration;
            use Hypervel\\Database\\Schema\\Blueprint;
            use Hypervel\\Support\\Facades\\Config;
            use Hypervel\\Support\\Facades\\DB;
            use Hypervel\\Support\\Facades\\Schema;

            {$statements}
            PHP), $file);

        return $aggregator;
    }

    /**
     * Aggregate a migration body on the PostgreSQL connection pgsql_paths, whose search path is a, then b.
     */
    private function withSearchPath(string $body, string $members = ''): SchemaAggregator
    {
        return $this->withConfig(
            ['database.connections.pgsql_paths' => ['driver' => 'pgsql', 'search_path' => 'a,b']],
            fn (): SchemaAggregator => $this->aggregate($body, 'pgsql_paths', members: $members),
        );
    }

    /**
     * Get the files declaring the given classes.
     *
     * @param class-string ...$classes
     * @return list<string>
     */
    private function fileNames(string ...$classes): array
    {
        return array_map(static fn (string $class): string => (string) (new ReflectionClass($class))->getFileName(), $classes);
    }

    /**
     * Get the facts of the connection a connection name's migrations run on.
     */
    private function schema(SchemaAggregator $aggregator, string $connection = 'mysql'): SchemaConnection
    {
        $schema = $this->findSchema($aggregator->connections, $connection);

        $this->assertNotNull($schema);

        return $schema;
    }

    /**
     * Get the facts of a table, failing when it is not known.
     */
    private function table(SchemaAggregator $aggregator, string $table, string $connection = 'mysql'): SchemaTable
    {
        $tableFacts = $this->findTable($aggregator->connections, $table, $connection);

        $this->assertNotNull($tableFacts, "The table [{$table}] is not known.");

        return $tableFacts;
    }

    /**
     * Get a table's columns as their read types (null when unknown) and nullability, or null when the table is not known.
     *
     * @return null|array<string, array{?string, bool}>
     */
    private function columns(SchemaAggregator $aggregator, string $table, string $connection = 'mysql'): ?array
    {
        return $this->describeColumns($aggregator->connections, $table, $connection);
    }
}

class SchemaAggregatorCustomTableModel extends Model
{
    /**
     * Get the table associated with the model.
     */
    public function getTable(): string
    {
        return 'users';
    }
}

class SchemaAggregatorConstructorTableModel extends Model
{
    /**
     * Create a new model instance.
     */
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->setTable('users');
    }
}
