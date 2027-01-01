<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database;

use Closure;
use Hypervel\Contracts\Events\Dispatcher as DispatcherContract;
use Hypervel\Database\Capsule\Manager as DB;
use Hypervel\Database\Console\PruneCommand;
use Hypervel\Database\Events\ModelPruningFinished;
use Hypervel\Database\Events\ModelPruningStarting;
use Hypervel\Database\Events\ModelsPruned;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Events\Dispatcher;
use Hypervel\Foundation\Application;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Tests\Database\Fixtures\Pruning\Models\NonPrunableTestModel;
use Hypervel\Tests\Database\Fixtures\Pruning\Models\NonPrunableTrait;
use Hypervel\Tests\Database\Fixtures\Pruning\Models\PrunableTestModelWithoutPrunableRecords;
use Hypervel\Tests\Database\Fixtures\Pruning\Models\PrunableTestModelWithPrunableRecords;
use Hypervel\Tests\Database\Fixtures\Pruning\Models\PrunableTestSoftDeletedModelWithPrunableRecords;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Foundation\Fixtures\Modules\Reports\Models\Report;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_column;
use function strtoupper;

class PruneCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Application::setInstance($container = new Application(__DIR__ . '/Fixtures/Pruning'));

        Closure::bind(
            fn () => $this->namespace = 'Hypervel\Tests\Database\Fixtures\Pruning\\',
            $container,
            Application::class,
        )();

        $container->useAppPath(__DIR__ . '/Fixtures/Pruning');

        $container->singleton(DispatcherContract::class, function () {
            return new Dispatcher;
        });

        $container->alias(DispatcherContract::class, 'events');

        $container->instance('env', 'development');
        $container->instance(ModuleRegistry::class, new ModuleRegistry([], __DIR__ . '/Fixtures/Pruning/vendor'));
    }

    public function testPrunableModelAndExceptWithEachOther(): void
    {
        $this->assertStringContainsString('The --model and --except options cannot be combined.', $this->rejectedOutput([
            '--model' => PrunableTestModelWithPrunableRecords::class,
            '--except' => PrunableTestModelWithPrunableRecords::class,
        ]));
    }

    #[TestWith(['model', [null]])]
    #[TestWith(['model', null])]
    #[TestWith(['model', ''])]
    #[TestWith(['model', []])]
    #[TestWith(['except', [null]])]
    #[TestWith(['except', null])]
    #[TestWith(['except', [PrunableTestModelWithoutPrunableRecords::class, ' ']])]
    #[TestWith(['path', [null]])]
    #[TestWith(['path', null])]
    #[TestWith(['path', ['app/Models', '']])]
    public function testABlankSelectionPrunesNothing(string $option, mixed $value): void
    {
        $this->assertStringContainsString("The --{$option} option requires a value.", $this->rejectedOutput(["--{$option}" => $value]));
    }

    public function testAnExclusionThatIsNotAModelIsRejected(): void
    {
        $this->assertStringContainsString(
            'The --except option requires model classes, [Missing\Model] given.',
            $this->rejectedOutput(['--except' => 'Missing\Model']),
        );
    }

    public function testPrunableModelWithPrunableRecords(): void
    {
        $output = $this->artisan(['--model' => PrunableTestModelWithPrunableRecords::class]);

        $output = $output->fetch();

        $this->assertStringContainsString(
            'Hypervel\Tests\Database\Fixtures\Pruning\Models\PrunableTestModelWithPrunableRecords',
            $output,
        );

        // Hypervel reports the final total without installing temporary event listeners.
        $this->assertStringContainsString(
            '20 records',
            $output,
        );
    }

    public function testPrunableTestModelWithoutPrunableRecords(): void
    {
        $observedEvents = [];
        $events = Application::getInstance()->make(DispatcherContract::class);
        $events->observe(
            ModelPruningStarting::class,
            static function (ModelPruningStarting $event) use (&$observedEvents): void {
                $observedEvents[] = $event;
            }
        );
        $events->observe(
            ModelPruningFinished::class,
            static function (ModelPruningFinished $event) use (&$observedEvents): void {
                $observedEvents[] = $event;
            }
        );
        $output = $this->artisan(['--model' => PrunableTestModelWithoutPrunableRecords::class]);

        $this->assertStringContainsString(
            'No prunable [Hypervel\Tests\Database\Fixtures\Pruning\Models\PrunableTestModelWithoutPrunableRecords] records found.',
            $output->fetch()
        );
        $this->assertSame([], $observedEvents);
    }

    public function testPrunableSoftDeletedModelWithPrunableRecords(): void
    {
        $db = new DB;
        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $db->bootEloquent();
        $db->setAsGlobal();
        DB::connection('default')->getSchemaBuilder()->create('prunables', function ($table) {
            $table->string('value')->nullable();
            $table->datetime('deleted_at')->nullable();
        });
        DB::connection('default')->table('prunables')->insert([
            ['value' => 1, 'deleted_at' => null],
            ['value' => 2, 'deleted_at' => '2021-12-01 00:00:00'],
            ['value' => 3, 'deleted_at' => null],
            ['value' => 4, 'deleted_at' => '2021-12-02 00:00:00'],
        ]);

        $output = $this->artisan(['--model' => PrunableTestSoftDeletedModelWithPrunableRecords::class]);

        $output = $output->fetch();

        $this->assertStringContainsString(
            'Hypervel\Tests\Database\Fixtures\Pruning\Models\PrunableTestSoftDeletedModelWithPrunableRecords',
            $output,
        );

        $this->assertStringContainsString(
            '2 records',
            $output,
        );

        $this->assertEquals(2, PrunableTestSoftDeletedModelWithPrunableRecords::withTrashed()->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNonPrunableTest(bool $pretend): void
    {
        $output = $this->artisan(['--model' => NonPrunableTestModel::class, '--pretend' => $pretend]);

        $this->assertStringContainsString(
            'No prunable [Hypervel\Tests\Database\Fixtures\Pruning\Models\NonPrunableTestModel] records found.',
            $output->fetch(),
        );
    }

    public function testNonPrunableTestWithATrait(): void
    {
        $output = $this->artisan(['--model' => [NonPrunableTrait::class, stdClass::class]]);

        $this->assertStringContainsString(
            'No prunable models found.',
            $output->fetch(),
        );
    }

    public function testNonModelFilesAreIgnoredTest(): void
    {
        $db = new DB;
        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $db->bootEloquent();
        $db->setAsGlobal();
        DB::connection('default')->getSchemaBuilder()->create('prunables', function (Blueprint $table): void {
            $table->string('name')->nullable();
            $table->string('value')->nullable();
            $table->datetime('deleted_at')->nullable();
        });

        $app = Application::getInstance();
        $app->usePackageRoot(__DIR__, false);
        $app->useAppPath(__DIR__ . '/Fixtures/Pruning/app');

        $output = $this->artisan(['--path' => 'Fixtures/Pruning/Models']);

        $output = $output->fetch();

        $this->assertStringContainsString(
            'Hypervel\Tests\Database\Fixtures\Pruning\Models\PrunableTestModelWithPrunableRecords',
            $output,
        );

        $this->assertStringContainsString('20 records', $output);

        $this->assertStringNotContainsString(
            'No prunable [Hypervel\Tests\Database\Fixtures\Pruning\Models\AbstractPrunableModel] records found.',
            $output,
        );

        $this->assertStringNotContainsString(
            'No prunable [Hypervel\Tests\Database\Fixtures\Pruning\Models\SomeClass] records found.',
            $output,
        );

        $this->assertStringNotContainsString(
            'No prunable [Hypervel\Tests\Database\Fixtures\Pruning\Models\SomeEnum] records found.',
            $output,
        );
    }

    public function testDefaultModelScanReportsAMismatchedNamespace(): void
    {
        Closure::bind(
            fn () => $this->namespace = 'Wrong\\',
            Application::getInstance(),
            Application::class,
        )();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Expected [Wrong\Models\\');
        $this->artisan([]);
    }

    public function testModuleModelsArePrunedWithoutThePathOption(): void
    {
        Application::getInstance()->instance(ModuleRegistry::class, ModuleFixtures::registry());
        $this->createModulePruningTables();

        $output = $this->artisan([])->fetch();

        $this->assertStringContainsString('Pruning [' . Report::class . '] records.', $output);
        $this->assertSame(['current'], DB::connection('default')->table('reports')->pluck('name')->all());
        $this->assertStringContainsString('Pruning [' . PrunableTestModelWithPrunableRecords::class . '] records.', $output);
    }

    /**
     * @param Closure(class-string): string $written
     */
    #[DataProvider('exclusionSpellings')]
    public function testExceptOptionExcludesAModelHoweverItsClassNameIsWritten(Closure $written): void
    {
        Application::getInstance()->instance(ModuleRegistry::class, ModuleFixtures::registry());
        $this->createModulePruningTables();

        $output = $this->artisan(['--except' => $written(Report::class)])->fetch();

        $this->assertStringNotContainsString('Pruning [' . Report::class . '] records.', $output);
        $this->assertStringContainsString('Pruning [' . PrunableTestModelWithPrunableRecords::class . '] records.', $output);
    }

    /**
     * @return iterable<string, array{Closure(class-string): string}>
     */
    public static function exclusionSpellings(): iterable
    {
        yield 'as declared' => [static fn (string $class): string => $class];
        yield 'leading backslash' => [static fn (string $class): string => '\\' . $class];
        yield 'different case' => [static fn (string $class): string => strtoupper($class)];
    }

    public function testModuleModelsArePrunedWhenTheApplicationHasNoModelsDirectory(): void
    {
        $app = Application::getInstance();

        // Forget the namespace so the command fails if it asks for one while every model is in a module.
        Closure::bind(
            fn () => $this->namespace = null,
            $app,
            Application::class,
        )();

        $app->useAppPath(__DIR__ . '/Fixtures/Pruning/Models');
        $app->instance(ModuleRegistry::class, ModuleFixtures::registry());
        $this->createModulePruningTables();

        $output = $this->artisan([])->fetch();

        $this->assertStringContainsString('Pruning [' . Report::class . '] records.', $output);
    }

    public function testTheCommandMayBePretended(): void
    {
        $db = new DB;
        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $db->bootEloquent();
        $db->setAsGlobal();
        DB::connection('default')->getSchemaBuilder()->create('prunables', function ($table) {
            $table->string('name')->nullable();
            $table->string('value')->nullable();
        });
        DB::connection('default')->table('prunables')->insert([
            ['name' => 'zain', 'value' => 1],
            ['name' => 'patrice', 'value' => 2],
            ['name' => 'amelia', 'value' => 3],
            ['name' => 'stuart', 'value' => 4],
            ['name' => 'bello', 'value' => 5],
        ]);

        $output = $this->artisan([
            '--model' => PrunableTestModelWithPrunableRecords::class,
            '--pretend' => true,
        ]);

        $this->assertStringContainsString(
            '3 [Hypervel\Tests\Database\Fixtures\Pruning\Models\PrunableTestModelWithPrunableRecords] records will be pruned.',
            $output->fetch(),
        );

        $this->assertEquals(5, PrunableTestModelWithPrunableRecords::count());
    }

    public function testTheCommandMayBePretendedOnSoftDeletedModel(): void
    {
        $db = new DB;
        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $db->bootEloquent();
        $db->setAsGlobal();
        DB::connection('default')->getSchemaBuilder()->create('prunables', function ($table) {
            $table->string('value')->nullable();
            $table->datetime('deleted_at')->nullable();
        });
        DB::connection('default')->table('prunables')->insert([
            ['value' => 1, 'deleted_at' => null],
            ['value' => 2, 'deleted_at' => '2021-12-01 00:00:00'],
            ['value' => 3, 'deleted_at' => null],
            ['value' => 4, 'deleted_at' => '2021-12-02 00:00:00'],
        ]);

        $output = $this->artisan([
            '--model' => PrunableTestSoftDeletedModelWithPrunableRecords::class,
            '--pretend' => true,
        ]);

        $this->assertStringContainsString(
            '2 [Hypervel\Tests\Database\Fixtures\Pruning\Models\PrunableTestSoftDeletedModelWithPrunableRecords] records will be pruned.',
            $output->fetch(),
        );

        $this->assertEquals(4, PrunableTestSoftDeletedModelWithPrunableRecords::withTrashed()->count());
    }

    public function testTheCommandDispatchesEvents(): void
    {
        $events = Application::getInstance()->make(DispatcherContract::class);
        $startingEvents = [];
        $prunedEvents = [];
        $finishedEvents = [];
        $eventOrder = [];
        $events->listen(ModelPruningStarting::class, static function (ModelPruningStarting $event) use (&$startingEvents, &$eventOrder): void {
            $startingEvents[] = $event;
            $eventOrder[] = $event::class;
        });
        $events->listen(ModelsPruned::class, static function (ModelsPruned $event) use (&$prunedEvents, &$eventOrder): void {
            $prunedEvents[] = $event;
            $eventOrder[] = $event::class;
        });
        $events->listen(ModelPruningFinished::class, static function (ModelPruningFinished $event) use (&$finishedEvents, &$eventOrder): void {
            $finishedEvents[] = $event;
            $eventOrder[] = $event::class;
        });

        $this->artisan(['--model' => PrunableTestModelWithPrunableRecords::class]);

        // Application listeners must survive the previous command invocation.
        $this->artisan(['--model' => PrunableTestModelWithPrunableRecords::class]);

        $this->assertCount(2, $startingEvents);
        $this->assertCount(4, $prunedEvents);
        $this->assertCount(2, $finishedEvents);
        $this->assertSame([
            ModelPruningStarting::class, ModelsPruned::class, ModelsPruned::class, ModelPruningFinished::class,
            ModelPruningStarting::class, ModelsPruned::class, ModelsPruned::class, ModelPruningFinished::class,
        ], $eventOrder);
        $this->assertSame([10, 20, 10, 20], array_column($prunedEvents, 'count'));
        $this->assertSame(
            [PrunableTestModelWithPrunableRecords::class],
            $startingEvents[0]->models,
        );
        $this->assertSame(
            [PrunableTestModelWithPrunableRecords::class],
            $finishedEvents[1]->models,
        );
    }

    /**
     * Create the tables of the application's prunable models and the reports module's model.
     */
    private function createModulePruningTables(): void
    {
        $db = new DB;
        $db->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $db->bootEloquent();
        $db->setAsGlobal();
        DB::connection('default')->getSchemaBuilder()->create('prunables', function (Blueprint $table): void {
            $table->string('value')->nullable();
            $table->datetime('deleted_at')->nullable();
        });
        DB::connection('default')->getSchemaBuilder()->create('reports', function (Blueprint $table): void {
            $table->string('name');
        });
        DB::connection('default')->table('reports')->insert([
            ['name' => 'expired'],
            ['name' => 'current'],
        ]);
    }

    protected function artisan($arguments)
    {
        $input = new ArrayInput($arguments);
        $output = new BufferedOutput;

        tap(new PruneCommand)
            ->setHypervel(Application::getInstance())
            ->run($input, $output);

        return $output;
    }

    /**
     * Run the command with a selection it must reject, and return what it printed.
     */
    private function rejectedOutput(array $arguments): string
    {
        $output = new BufferedOutput;

        $this->assertSame(PruneCommand::FAILURE, tap(new PruneCommand)
            ->setHypervel(Application::getInstance())
            ->run(new ArrayInput($arguments), $output));

        return $output->fetch();
    }
}
