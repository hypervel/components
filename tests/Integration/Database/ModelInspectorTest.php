<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database;

use Hypervel\Database\Console\ShowModelCommand;
use Hypervel\Database\Eloquent\Attributes\CollectedBy;
use Hypervel\Database\Eloquent\Attributes\ObservedBy;
use Hypervel\Database\Eloquent\Attributes\UseEloquentBuilder;
use Hypervel\Database\Eloquent\Attributes\UseResource;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\ModelInfo;
use Hypervel\Database\Eloquent\ModelInspector;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Http\Fixtures\ModelInspectorTestModelResource;
use LogicException;
use Symfony\Component\Console\Tester\CommandTester;

use function json_decode;

class ModelInspectorTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        // Must be called before parent::setUp() so DatabaseMigrations
        // doesn't bind mock output during migrate:fresh
        parent::setUp();
    }

    protected function afterRefreshingDatabase(): void
    {
        Schema::create('parent_test_models', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable();
        });
        Schema::create('model_info_extractor_test_model', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid();
            $table->string('name');
            $table->boolean('a_bool');
            $table->foreignId('parent_test_model_id')->constrained();
            $table->timestamp('nullable_date')->nullable();
            $table->timestamps();
        });
    }

    public function testExtractsModelData(): void
    {
        $extractor = new ModelInspector($this->app);
        $modelInfo = $extractor->inspect(ModelInspectorTestModel::class);
        $this->assertModelInfo($modelInfo);
        $this->assertSame(ModelInspectorTestModelEloquentCollection::class, $modelInfo['collection']);
        $this->assertSame(ModelInspectorTestModelBuilder::class, $modelInfo['builder']);
        $this->assertSame(ModelInspectorTestModelResource::class, $modelInfo['resource']);
    }

    public function testInspectionFindsDelegatedRelationsWithoutCallingActions(): void
    {
        $model = (new ModelInspector($this->app))->inspect(ParentTestModel::class);

        $this->assertEqualsCanonicalizing(['children', 'firstChild'], $model->relations->pluck('name')->all());
    }

    public function testInspectionIdentifiesModelEventListeners(): void
    {
        $observer = new ModelInspectorTestModelObserver;
        ModelInspectorTestModelWithDefault::created($observer);
        ModelInspectorTestModelWithDefault::created([$observer, 'created']);
        ModelInspectorTestModelWithDefault::created([ModelInspectorTestModelObserver::class, 'created']);
        ModelInspectorTestModelWithDefault::created(static function (): void {});

        $model = (new ModelInspector($this->app))->inspect(ModelInspectorTestModelWithDefault::class);

        $this->assertSame([
            ModelInspectorTestModelObserver::class . '@__invoke',
            ModelInspectorTestModelObserver::class . '@created',
            ModelInspectorTestModelObserver::class . '@created',
            'Closure',
        ], $model->observers[0]['observer']);
    }

    public function testInspectionPreservesNumericNamesAndAppliesBothVisibilityLists(): void
    {
        Schema::create('metrics', function (Blueprint $table): void {
            $table->timestamp('0');
            $table->string('00');
            $table->string('07');
            $table->integer('8');
        });

        $attributes = (new ModelInspector($this->app))->inspect(InspectedMetric::class)['attributes']->keyBy('name');

        $this->assertSame('datetime', $attributes['0']['cast']);
        $this->assertSame('int', $attributes['8']['cast']);
        $this->assertTrue($attributes['0']['hidden']);
        $this->assertFalse($attributes['00']['hidden']);
        $this->assertTrue($attributes['07']['hidden']);
        $this->assertFalse($attributes['8']['hidden']);
        $this->assertSame('7', $attributes['7']['name']);
        $this->assertTrue($attributes['7']['appended']);
    }

    public function testCommandReturnsJson(): void
    {
        $output = $this->artisan('model:show', ['model' => ModelInspectorTestModel::class, '--json' => true])->assertSuccessful()->output();
        $this->assertJson($output);
        $modelInfo = json_decode($output, true);
        $this->assertModelInfo($modelInfo);
    }

    public function testCommandReportsAnUnknownModelOnTheErrorStream(): void
    {
        $command = $this->app->make(ShowModelCommand::class);
        $command->setHypervel($this->app);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['model' => 'App\Models\Missing', '--json' => true], ['capture_stderr_separately' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertSame('', $tester->getDisplay());
        $this->assertStringContainsString('App\Models\Missing', $tester->getErrorOutput());
    }

    #[RequiresDatabase(['pgsql', 'sqlite'])]
    public function testPartialUniqueIndexDoesNotMakeTheAttributeGloballyUnique(): void
    {
        DB::statement('CREATE UNIQUE INDEX partial_name ON model_info_extractor_test_model (name) WHERE nullable_date IS NOT NULL');
        Schema::table('model_info_extractor_test_model', function (Blueprint $table): void {
            $table->unique('uuid');
        });

        $attributes = (new ModelInspector($this->app))->inspect(ModelInspectorTestModel::class)['attributes']->keyBy('name');

        $this->assertFalse($attributes['name']['unique']);
        $this->assertTrue($attributes['uuid']['unique']);
    }

    public function testCommandPreservesAttributeDefaults(): void
    {
        $modelInfo = $this->artisan('model:show', ['model' => ModelInspectorTestModelWithDefault::class, '--json' => true])->assertSuccessful()->json();

        $this->assertSame('<info>Pending</info> a\>b', $modelInfo['attributes'][2]['default']);

        $result = $this->artisan('model:show', ['model' => ModelInspectorTestModelWithDefault::class, '-v' => true])->assertSuccessful();

        $this->assertStringContainsString('default: <info>Pending</info> a\>b', $result->output());
    }

    /**
     * Assert the extracted model details.
     */
    private function assertModelInfo(ModelInfo|array $modelInfo): void
    {
        $this->assertEquals(ModelInspectorTestModel::class, $modelInfo['class']);
        $this->assertEquals(Schema::getConnection()->getConfig()['name'], $modelInfo['database']);
        $this->assertSame('model_info_extractor_test_model', $modelInfo['table']);
        $this->assertNull($modelInfo['policy']);
        $this->assertCount(8, $modelInfo['attributes']);

        $this->assertAttributes([
            'name' => 'id',
            'increments' => true,
            'nullable' => false,
            'default' => null,
            'unique' => true,
            'fillable' => true,
            'hidden' => false,
            'appended' => null,
            'cast' => null,
        ], $modelInfo['attributes'][0]);

        $this->assertAttributes([
            'name' => 'uuid',
            'increments' => false,
            'nullable' => false,
            'default' => null,
            'unique' => false,
            'fillable' => true,
            'hidden' => false,
            'appended' => null,
            'cast' => null,
        ], $modelInfo['attributes'][1]);

        $this->assertAttributes([
            'name' => 'name',
            'increments' => false,
            'nullable' => false,
            'default' => null,
            'unique' => false,
            'fillable' => false,
            'hidden' => false,
            'appended' => null,
            'cast' => null,
        ], $modelInfo['attributes'][2]);

        $this->assertAttributes([
            'name' => 'a_bool',
            'increments' => false,
            'nullable' => false,
            'default' => null,
            'unique' => false,
            'fillable' => true,
            'hidden' => false,
            'appended' => null,
            'cast' => 'bool',
        ], $modelInfo['attributes'][3]);

        $this->assertAttributes([
            'name' => 'parent_test_model_id',
            'increments' => false,
            'nullable' => false,
            'default' => null,
            'unique' => false,
            'fillable' => true,
            'hidden' => false,
            'appended' => null,
            'cast' => null,
        ], $modelInfo['attributes'][4]);

        $this->assertAttributes([
            'name' => 'nullable_date',
            'increments' => false,
            'nullable' => true,
            'default' => null,
            'unique' => false,
            'fillable' => true,
            'hidden' => false,
            'appended' => null,
            'cast' => 'datetime',
        ], $modelInfo['attributes'][5]);

        $this->assertAttributes([
            'name' => 'created_at',
            'increments' => false,
            'nullable' => true,
            'default' => null,
            'unique' => false,
            'fillable' => true,
            'hidden' => false,
            'appended' => null,
            'cast' => 'datetime',
        ], $modelInfo['attributes'][6]);

        $this->assertAttributes([
            'name' => 'updated_at',
            'increments' => false,
            'nullable' => true,
            'default' => null,
            'unique' => false,
            'fillable' => true,
            'hidden' => false,
            'appended' => null,
            'cast' => 'datetime',
        ], $modelInfo['attributes'][7]);

        $this->assertCount(1, $modelInfo['relations']);
        $this->assertEqualsCanonicalizing([
            'name' => 'parentModel',
            'type' => 'BelongsTo',
            'related' => 'Hypervel\Tests\Integration\Database\ParentTestModel',
        ], $modelInfo['relations'][0]);

        $this->assertEmpty($modelInfo['events']);
        $this->assertCount(1, $modelInfo['observers']);
        $this->assertSame('created', $modelInfo['observers'][0]['event']);
        $this->assertCount(1, $modelInfo['observers'][0]['observer']);
        $this->assertSame('Hypervel\Tests\Integration\Database\ModelInspectorTestModelObserver@created', $modelInfo['observers'][0]['observer'][0]);
        $this->assertEquals(ModelInspectorTestModelEloquentCollection::class, $modelInfo['collection']);
        $this->assertEquals(ModelInspectorTestModelBuilder::class, $modelInfo['builder']);
    }

    /**
     * Assert the database-independent column attributes.
     */
    private function assertAttributes(array $expectedAttributes, array $actualAttributes): void
    {
        foreach (['name', 'increments', 'nullable', 'unique', 'fillable', 'hidden', 'appended', 'cast'] as $key) {
            $this->assertEquals($expectedAttributes[$key], $actualAttributes[$key]);
        }
        // We ignore type because it varies from DB to DB
        $this->assertArrayHasKey('type', $actualAttributes);
        $this->assertArrayHasKey('default', $actualAttributes);
    }
}

#[ObservedBy(ModelInspectorTestModelObserver::class)]
#[CollectedBy(ModelInspectorTestModelEloquentCollection::class)]
#[UseResource(ModelInspectorTestModelResource::class)]
#[UseEloquentBuilder(ModelInspectorTestModelBuilder::class)]
class ModelInspectorTestModel extends Model
{
    use HasUuids;

    public ?string $table = 'model_info_extractor_test_model';

    protected array $guarded = ['name'];

    protected array $casts = ['nullable_date' => 'datetime', 'a_bool' => 'bool'];

    /**
     * Get the parent model relationship.
     */
    public function parentModel(): BelongsTo
    {
        return $this->belongsTo(ParentTestModel::class);
    }
}

class InspectedMetric extends Model
{
    public const ?string CREATED_AT = '0';

    public const ?string UPDATED_AT = '8';

    protected ?string $table = 'metrics';

    protected array $casts = ['8' => 'int'];

    protected array $visible = ['0', '00', '7', 8];

    protected array $hidden = [0];

    protected array $appends = ['7'];

    /**
     * Get the calculated metric.
     */
    public function get7Attribute(): int
    {
        return 7;
    }
}

class ParentTestModel extends Model
{
    public ?string $table = 'parent_test_models';

    public bool $timestamps = false;

    /**
     * Get the children without a declared return type.
     */
    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * Get the first child.
     */
    public function firstChild(): Relation
    {
        return $this->children()->one();
    }

    /**
     * Delete the children of a persisted parent.
     */
    public function deleteChildren(): void
    {
        if (! $this->exists) {
            throw new LogicException('Cannot delete children of an unsaved parent.');
        }

        $this->hasMany(self::class, 'parent_id')->delete();
    }
}

class ModelInspectorTestModelWithDefault extends Model
{
    public ?string $table = 'model_info_extractor_test_model';

    protected array $attributes = ['name' => '<info>Pending</info> a\>b'];
}

class ModelInspectorTestModelObserver
{
    /**
     * Handle the model event when registered as an instance.
     */
    public function __invoke(): void
    {
    }

    /**
     * Handle the model's created event.
     */
    public function created(): void
    {
    }
}

class ModelInspectorTestModelEloquentCollection extends Collection
{
}

class ModelInspectorTestModelBuilder extends Builder
{
}
