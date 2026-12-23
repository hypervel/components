<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\DatabaseEloquentModelAttributesTest;

use Closure;
use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\Eloquent\Attributes\Appends;
use Hypervel\Database\Eloquent\Attributes\Connection;
use Hypervel\Database\Eloquent\Attributes\DateFormat;
use Hypervel\Database\Eloquent\Attributes\Fillable;
use Hypervel\Database\Eloquent\Attributes\Guarded;
use Hypervel\Database\Eloquent\Attributes\Hidden;
use Hypervel\Database\Eloquent\Attributes\Refreshes;
use Hypervel\Database\Eloquent\Attributes\RouteKey;
use Hypervel\Database\Eloquent\Attributes\Table;
use Hypervel\Database\Eloquent\Attributes\Touches;
use Hypervel\Database\Eloquent\Attributes\Unguarded;
use Hypervel\Database\Eloquent\Attributes\Visible;
use Hypervel\Database\Eloquent\Attributes\WithoutIncrementing;
use Hypervel\Database\Eloquent\Attributes\WithoutTimestamps;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphPivot;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use UnitEnum;

use function serialize;
use function unserialize;

class DatabaseEloquentModelAttributesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $db = new DB;

        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $db->bootEloquent();
        $db->setAsGlobal();

        Model::clearBootedModels();
    }

    // REMOVED: Table and primary key attributes. Model settings are inherited independently as properties.

    #[DataProvider('unsupportedModelSettings')]
    public function testUnsupportedModelSettingsNameTheirReplacement(Closure $create, string $replacement): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($replacement);

        $create();
    }

    /**
     * Provide model declarations that would otherwise be silently ignored.
     */
    public static function unsupportedModelSettings(): array
    {
        return [
            'Table' => [static fn () => new class extends ModelWithTableDeclaration {}, '$table'],
            'Connection' => [static fn () => new #[Connection] class extends Model {}, '$connection'],
            'DateFormat' => [static fn () => new #[DateFormat] class extends Model {}, '$dateFormat'],
            'WithoutIncrementing' => [static fn () => new #[WithoutIncrementing] class extends Model {}, '$incrementing'],
            'WithoutTimestamps' => [static fn () => new #[WithoutTimestamps] class extends Model {}, '$timestamps'],
            'Fillable' => [static fn () => new #[Fillable] class extends Model {}, '$fillable'],
            'Guarded' => [static fn () => new #[Guarded] class extends Model {}, '$guarded'],
            'Unguarded' => [static fn () => new #[Unguarded] class extends Model {}, '$guarded'],
            'Hidden' => [static fn () => new class extends Model {
                use HidesPassword;
            }, '$hidden'],
            'Visible' => [static fn () => new #[Visible] class extends Model {}, '$visible'],
            'Appends' => [static fn () => new #[Appends] class extends Model {}, '$appends'],
            'Touches' => [static fn () => new #[Touches] class extends Model {}, '$touches'],
            'Refreshes' => [static fn () => new #[Refreshes] class extends Model {}, '$refreshes'],
            'builder' => [static fn () => new class extends Model {
                protected static string $builder = Builder::class;
            }, '#[UseEloquentBuilder]'],
            'collection' => [static fn () => new class extends Model {
                protected static string $collectionClass = Collection::class;
            }, '#[CollectedBy]'],
        ];
    }

    public function testPrimaryKeyCanBeDisabledByPropertyOrSetter(): void
    {
        $model = new ModelWithoutPrimaryKey;

        $this->assertNull($model->getKeyName());
        $this->assertFalse($model->getIncrementing());
        $this->assertNull($model->getKey());
        $this->assertSame([], $model->getCasts());

        $model->setKeyName('id');
        $this->assertSame(['id' => 'int'], $model->getCasts());

        $model->setKeyName(null);
        $this->assertNull($model->getKeyName());
        $this->assertSame([], $model->getCasts());
    }

    public function testIncrementingUsesTheOverriddenKeyName(): void
    {
        $keyless = new class extends Model {
            /**
             * Get the primary key for the model.
             */
            public function getKeyName(): ?string
            {
                return null;
            }
        };

        $this->assertFalse($keyless->getIncrementing());
        $this->assertSame([], $keyless->getCasts());

        $keyed = new class extends Model {
            protected ?string $primaryKey = null;

            /**
             * Get the primary key for the model.
             */
            public function getKeyName(): string
            {
                return 'row_id';
            }
        };

        $this->assertTrue($keyed->getIncrementing());
        $this->assertSame(['row_id' => 'int'], $keyed->getCasts());
    }

    public function testKeylessModelsCanBeInsertedAndRetrieved(): void
    {
        DB::schema()->create('keyless_records', function (Blueprint $table): void {
            $table->string('name');
        });

        $model = new ModelWithoutPrimaryKey;
        $model->setTable('keyless_records');
        $model->timestamps = false;
        $model->name = 'Taylor';

        $this->assertTrue($model->save());
        $this->assertTrue($model->exists);
        $this->assertNull($model->getKey());
        $this->assertSame(['name' => 'Taylor'], $model->getAttributes());
        $this->assertSame(['name' => 'Taylor'], $model->newQuery()->first()->toArray());

        $another = $model->replicate();
        $another->setTable('keyless_records');
        $another->timestamps = false;
        $another->name = 'Abigail';

        $this->assertTrue($another->saveOrIgnore());
        $this->assertSame(['Taylor', 'Abigail'], $model->newQuery()->pluck('name')->all());
    }

    #[TestWith(['save'])]
    #[TestWith(['refresh'])]
    #[TestWith(['delete'])]
    public function testKeylessModelsRejectOperationsRequiringAnIdentity(string $operation): void
    {
        $model = new ModelWithoutPrimaryKey;
        $model->timestamps = false;
        $model->exists = true;
        $model->name = 'Taylor';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('No primary key defined on model.');

        $model->{$operation}();
    }

    public function testKeylessModelsCanSupplyTheirOwnSaveKeys(): void
    {
        DB::schema()->create('keyless_records', function (Blueprint $table): void {
            $table->string('tenant');
            $table->string('name');
            $table->integer('visits');
        });

        DB::table('keyless_records')->insert([
            ['tenant' => 'first', 'name' => 'Taylor', 'visits' => 1],
            ['tenant' => 'second', 'name' => 'Taylor', 'visits' => 1],
        ]);

        $model = new class extends ModelWithoutPrimaryKey {
            protected ?string $table = 'keyless_records';

            public bool $timestamps = false;

            /**
             * Set the keys for a save update query.
             */
            protected function setKeysForSaveQuery(Builder $query): Builder
            {
                return $query->where('tenant', $this->tenant)->where('name', $this->name);
            }
        };

        $record = $model->newQuery()->where('tenant', 'first')->first();
        $record->visits = 2;

        $this->assertTrue($record->save());
        $this->assertSame(['first' => 2, 'second' => 1], DB::table('keyless_records')->pluck('visits', 'tenant')->all());
    }

    // REMOVED: Primary key and incrementing attribute precedence.

    public function testPivotCanEnableIncrementing(): void
    {
        $model = new PivotWithIncrementing;

        $this->assertTrue($model->getIncrementing());
    }

    public function testConnection(): void
    {
        $model = new ModelWithConnection;

        $this->assertSame('secondary', $model->getConnectionName());
    }

    public function testConnectionPropertyWithUnitEnum(): void
    {
        $model = new ModelWithUnitEnumConnection;

        $this->assertSame('secondary', $model->getConnectionName());
    }

    public function testConnectionPropertyWithBackedEnum(): void
    {
        $model = new ModelWithBackedEnumConnection;

        $this->assertSame('secondary', $model->getConnectionName());
    }

    public function testConnectionPropertyWithIntegerBackedEnum(): void
    {
        $model = new ModelWithIntegerBackedEnumConnection;

        $this->assertSame('0', $model->getConnectionName());
    }

    // REMOVED: Connection attribute precedence across model classes.

    public function testInheritedLocationPropertiesPreserveValuesAssignedDuringConstruction(): void
    {
        $initializedByTrait = new class extends ModelWithLocationProperties {
            use SetsRuntimeModelLocation;
        };

        $this->assertSame('runtime_table', $initializedByTrait->getTable());
        $this->assertSame('runtime_connection', $initializedByTrait->getConnectionName());

        $initializedByConstructor = new class extends ModelWithLocationProperties {
            /**
             * Set runtime configuration before initializing the model.
             */
            public function __construct(array $attributes = [])
            {
                $this->setTable('runtime_table');
                $this->setConnection('runtime_connection');

                parent::__construct($attributes);
            }
        };

        $this->assertSame('runtime_table', $initializedByConstructor->getTable());
        $this->assertSame('runtime_connection', $initializedByConstructor->getConnectionName());
    }

    // REMOVED: Timestamp, date format and mass assignment attributes.

    public function testGuardedPropertyIsInherited(): void
    {
        $model = new ModelExtendingGuardedParent;

        $this->assertSame(['id', 'secret'], $model->getGuarded());
    }

    public function testGuardedPropertyOnPivot(): void
    {
        $model = new GuardedPivot;

        $this->assertSame(['id', 'secret'], $model->getGuarded());
    }

    public function testGuardedPropertyOnMorphPivot(): void
    {
        $model = new GuardedMorphPivot;

        $this->assertSame(['id', 'secret'], $model->getGuarded());
    }

    // REMOVED: Guarded and Unguarded attributes on pivots.

    public function testPivotStaysUnguarded(): void
    {
        $model = new Pivot;

        $this->assertSame([], $model->getGuarded());
        $this->assertFalse($model->isGuarded('anything'));
    }

    public function testEmptyGuardedPropertyIsNotTreatedAsUnset(): void
    {
        $this->assertSame([], (new ModelWithEmptyGuardedProperty)->getGuarded());
    }

    public function testChildGuardedPropertyOverridesInheritedUnguardedProperty(): void
    {
        $model = new ModelWithGuardedPropertyExtendingUnguardedParent;
        $anonymousModel = new class extends UnguardedBaseModel {
            protected array $guarded = ['*'];
        };

        $this->assertSame(['*'], $model->getGuarded());
        $this->assertSame(['*'], $anonymousModel->getGuarded());
    }

    public function testChildUnguardedPropertyOverridesInheritedGuardedProperty(): void
    {
        $model = new ModelWithUnguardedPropertyExtendingGuardedParent;

        $this->assertSame([], $model->getGuarded());
    }

    public function testGuardSetBeforeParentConstructionOverridesTheDefault(): void
    {
        $this->assertSame(['runtime'], (new ModelWithPreParentGuardConfiguration)->getGuarded());
    }

    // REMOVED: Visibility, appended attributes and relationship settings from class attributes.

    public function testMergeFillableWorksWithProperty(): void
    {
        $model = new ModelWithFillableProperty;

        $this->assertSame(['name', 'email'], $model->getFillable());

        $model->mergeFillable(['phone']);

        $this->assertSame(['name', 'email', 'phone'], $model->getFillable());
    }

    public function testMergeHiddenWorksWithProperty(): void
    {
        $model = new ModelWithHiddenProperty;

        $this->assertSame(['password', 'secret'], $model->getHidden());

        $model->mergeHidden(['api_key']);

        $this->assertSame(['password', 'secret', 'api_key'], $model->getHidden());
    }

    public function testMergeFillableWithEmptyArrayIsNoop(): void
    {
        $model = new ModelWithFillableProperty;
        $original = $model->getFillable();

        $result = $model->mergeFillable([]);

        $this->assertSame($model, $result);
        $this->assertSame($original, $model->getFillable());
    }

    public function testMergeHiddenWithEmptyArrayIsNoop(): void
    {
        $model = new ModelWithHiddenProperty;
        $original = $model->getHidden();

        $result = $model->mergeHidden([]);

        $this->assertSame($model, $result);
        $this->assertSame($original, $model->getHidden());
    }

    public function testMergeVisibleWithEmptyArrayIsNoop(): void
    {
        $model = new ModelWithVisibleProperty;
        $original = $model->getVisible();

        $result = $model->mergeVisible([]);

        $this->assertSame($model, $result);
        $this->assertSame($original, $model->getVisible());
    }

    public function testMergeAppendsWithEmptyArrayIsNoop(): void
    {
        $model = new ModelWithAppendsProperty;
        $original = $model->getAppends();

        $result = $model->mergeAppends([]);

        $this->assertSame($model, $result);
        $this->assertSame($original, $model->getAppends());
    }

    public function testSetFillableOverridesProperty(): void
    {
        $model = new ModelWithFillableProperty;

        $this->assertSame(['name', 'email'], $model->getFillable());

        $model->fillable(['only_this']);

        $this->assertSame(['only_this'], $model->getFillable());
    }

    public function testSetHiddenOverridesProperty(): void
    {
        $model = new ModelWithHiddenProperty;

        $this->assertSame(['password', 'secret'], $model->getHidden());

        $model->setHidden(['only_this']);

        $this->assertSame(['only_this'], $model->getHidden());
    }

    // REMOVED: Timestamp attribute lookup when deciding whether to touch a model.

    public function testIsIgnoringTouchAfterModelIsConstructed(): void
    {
        new ModelWithTableAndTimestampsDisabled;

        $this->assertTrue(ModelWithTableAndTimestampsDisabled::isIgnoringTouch());
    }

    public function testCheckingForIgnoredTouchesPreservesTheTableAndTimestamps(): void
    {
        ModelWithTableAndTimestampsDisabled::isIgnoringTouch();

        $model = new ModelWithTableAndTimestampsDisabled;

        $this->assertSame('collision_table', $model->getTable());
        $this->assertFalse($model->usesTimestamps());
    }

    public function testCastsAreInitializedWhenAConstructorlessModelIsUnserialized(): void
    {
        $model = (new ReflectionClass(SerializableConfiguredModel::class))->newInstanceWithoutConstructor();

        $unserialized = unserialize(serialize($model));

        $this->assertInstanceOf(SerializableConfiguredModel::class, $unserialized);
        $this->assertSame('string', $unserialized->getCasts()['payload']);
    }

    public function testRuntimeModelConfigurationSurvivesSerialization(): void
    {
        SerializableConfiguredModel::$initializerRuns = 0;

        $model = new SerializableConfiguredModel;
        $model->guard(['*']);
        $model->fillable(['runtime_fillable']);
        $model->setHidden(['runtime_hidden']);
        $model->setVisible(['runtime_visible']);
        $model->setAppends(['runtime_append']);
        $model->mergeCasts(['payload' => 'integer']);
        $model->setRawAttributes(['payload' => '42']);
        $model->replaceTouchedRelations([]);
        $model->timestamps = true;
        $model->setTable('runtime_table');
        $model->setConnection('default');
        $model->setKeyName('id');
        $model->setKeyType('int');
        $model->setIncrementing(true);
        $model->setDateFormat('Y-m-d');

        $unserialized = unserialize(serialize($model));

        $this->assertInstanceOf(SerializableConfiguredModel::class, $unserialized);
        $this->assertSame(['*'], $unserialized->getGuarded());
        $this->assertSame(['runtime_fillable'], $unserialized->getFillable());
        $this->assertSame(['runtime_hidden'], $unserialized->getHidden());
        $this->assertSame(['runtime_visible'], $unserialized->getVisible());
        $this->assertSame(['runtime_append'], $unserialized->getAppends());
        $this->assertSame('integer', $unserialized->getCasts()['payload']);
        $this->assertSame(42, $unserialized->getAttribute('payload'));
        $this->assertSame([], $unserialized->getTouchedRelations());
        $this->assertTrue($unserialized->usesTimestamps());
        $this->assertSame('runtime_table', $unserialized->getTable());
        $this->assertSame('default', $unserialized->getConnectionName());
        $this->assertSame('id', $unserialized->getKeyName());
        $this->assertSame('int', $unserialized->getKeyType());
        $this->assertTrue($unserialized->getIncrementing());
        $this->assertSame('Y-m-d', $unserialized->getDateFormat());
        $this->assertSame(2, SerializableConfiguredModel::$initializerRuns);
    }

    public function testTraitInitializerMergesAppendsWithProperty(): void
    {
        $model = new ModelWithAppendsPropertyAndTrait;

        $this->assertEqualsCanonicalizing(['full_name', 'is_admin', 'url'], $model->getAppends());
    }

    public function testTraitInitializerMergesHiddenWithProperty(): void
    {
        $model = new ModelWithHiddenPropertyAndTrait;

        $this->assertEqualsCanonicalizing(['password', 'secret', 'api_token'], $model->getHidden());
    }

    public function testTraitInitializerMergesVisibleWithProperty(): void
    {
        $model = new ModelWithVisiblePropertyAndTrait;

        $this->assertEqualsCanonicalizing(['id', 'name', 'email'], $model->getVisible());
    }

    public function testTraitInitializerMergesFillableWithProperty(): void
    {
        $model = new ModelWithFillablePropertyAndTrait;

        $this->assertEqualsCanonicalizing(['name', 'email', 'phone'], $model->getFillable());
    }

    // REMOVED: Model configuration attributes on traits and their precedence over properties.

    public function testClassAttributesAreNotResolvedAgainAfterClearingBootedModels(): void
    {
        $routeKey = ModelWithAttributesResolvedOnce::routeKeyAttribute();

        Model::clearBootedModels();
        $model = new ModelWithAttributesResolvedOnce;

        $this->assertSame($routeKey, ModelWithAttributesResolvedOnce::routeKeyAttribute());
        $this->assertSame('slug', $model->getRouteKeyName());
    }
}

#[RouteKey('slug')]
class ModelWithAttributesResolvedOnce extends Model
{
    public static function routeKeyAttribute(): ?RouteKey
    {
        return static::resolveClassAttribute(RouteKey::class);
    }
}

enum ConnectionUnitEnum
{
    case secondary;
}

enum ConnectionBackedEnum: string
{
    case Secondary = 'secondary';
}

enum ConnectionIntegerBackedEnum: int
{
    case Zero = 0;
}

#[Table('orders')]
class ModelWithTableDeclaration extends Model
{
}

#[Hidden('password')]
trait HidesPassword
{
}

class ModelWithoutPrimaryKey extends Model
{
    protected ?string $primaryKey = null;
}

class PivotWithIncrementing extends Pivot
{
    public bool $incrementing = true;
}

class ModelWithConnection extends Model
{
    protected UnitEnum|string|null $connection = 'secondary';
}

class ModelWithUnitEnumConnection extends Model
{
    protected UnitEnum|string|null $connection = ConnectionUnitEnum::secondary;
}

class ModelWithBackedEnumConnection extends Model
{
    protected UnitEnum|string|null $connection = ConnectionBackedEnum::Secondary;
}

class ModelWithIntegerBackedEnumConnection extends Model
{
    protected UnitEnum|string|null $connection = ConnectionIntegerBackedEnum::Zero;
}

trait SetsRuntimeModelLocation
{
    /**
     * Configure the model's table and connection during initialization.
     */
    protected function initializeSetsRuntimeModelLocation(): void
    {
        $this->setTable('runtime_table');
        $this->setConnection('runtime_connection');
    }
}

class ModelWithLocationProperties extends Model
{
    protected ?string $table = 'parent_table';

    protected UnitEnum|string|null $connection = 'secondary';
}

class ModelWithTableAndTimestampsDisabled extends Model
{
    protected ?string $table = 'collision_table';

    public bool $timestamps = false;
}

class ModelWithFillableProperty extends Model
{
    protected array $fillable = ['name', 'email'];
}

class ModelWithHiddenProperty extends Model
{
    protected array $hidden = ['password', 'secret'];
}

class ModelWithVisibleProperty extends Model
{
    protected array $visible = ['id', 'name'];
}

class ModelWithAppendsProperty extends Model
{
    protected array $appends = ['full_name', 'is_admin'];
}

class GuardedBaseModel extends Model
{
    protected array $guarded = ['id', 'secret'];
}

class ModelExtendingGuardedParent extends GuardedBaseModel
{
}

class ModelWithEmptyGuardedProperty extends Model
{
    protected array $guarded = [];
}

class GuardedPivot extends Pivot
{
    protected array $guarded = ['id', 'secret'];
}

class GuardedMorphPivot extends MorphPivot
{
    protected array $guarded = ['id', 'secret'];
}

class UnguardedBaseModel extends Model
{
    protected array $guarded = [];
}

class ModelWithGuardedPropertyExtendingUnguardedParent extends UnguardedBaseModel
{
    protected array $guarded = ['*'];
}

class ModelWithUnguardedPropertyExtendingGuardedParent extends GuardedBaseModel
{
    protected array $guarded = [];
}

class ModelWithPreParentGuardConfiguration extends UnguardedBaseModel
{
    /**
     * Create a new model instance.
     *
     * @param array<string, mixed> $attributes
     */
    public function __construct(array $attributes = [])
    {
        $this->guard(['runtime']);

        parent::__construct($attributes);
    }
}

trait AddsUrlAppend
{
    /**
     * Append the URL attribute.
     */
    protected function initializeAddsUrlAppend(): void
    {
        $this->mergeAppends(['url']);
    }
}

trait AddsApiTokenHidden
{
    /**
     * Hide the API token attribute.
     */
    protected function initializeAddsApiTokenHidden(): void
    {
        $this->mergeHidden(['api_token']);
    }
}

trait AddsEmailVisible
{
    /**
     * Make the email attribute visible.
     */
    protected function initializeAddsEmailVisible(): void
    {
        $this->mergeVisible(['email']);
    }
}

trait AddsPhoneFillable
{
    /**
     * Make the phone attribute fillable.
     */
    protected function initializeAddsPhoneFillable(): void
    {
        $this->mergeFillable(['phone']);
    }
}

class ModelWithAppendsPropertyAndTrait extends ModelWithAppendsProperty
{
    use AddsUrlAppend;
}

class ModelWithHiddenPropertyAndTrait extends ModelWithHiddenProperty
{
    use AddsApiTokenHidden;
}

class ModelWithVisiblePropertyAndTrait extends ModelWithVisibleProperty
{
    use AddsEmailVisible;
}

class ModelWithFillablePropertyAndTrait extends ModelWithFillableProperty
{
    use AddsPhoneFillable;
}

trait CountsModelInitializations
{
    protected function initializeCountsModelInitializations(): void
    {
        ++static::$initializerRuns;
    }
}

class SerializableConfiguredModel extends Model
{
    use CountsModelInitializations;

    public static int $initializerRuns = 0;

    protected ?string $table = 'configured_table';

    protected ?string $primaryKey = 'uuid';

    protected string $keyType = 'string';

    public bool $incrementing = false;

    public bool $timestamps = false;

    protected UnitEnum|string|null $connection = 'secondary';

    protected ?string $dateFormat = 'U';

    protected array $fillable = ['class_fillable'];

    protected array $guarded = [];

    protected array $hidden = ['class_hidden'];

    protected array $visible = ['class_visible'];

    protected array $appends = ['class_append'];

    protected array $touches = ['class_touch'];

    /**
     * Replace the touched relationships.
     *
     * @param array<int, string> $relations
     */
    public function replaceTouchedRelations(array $relations): void
    {
        $this->touches = $relations;
    }

    /**
     * Get the model's casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['payload' => 'string'];
    }
}
