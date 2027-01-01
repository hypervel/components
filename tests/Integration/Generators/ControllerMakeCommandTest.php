<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

use function dirname;
use function file_put_contents;

class ControllerMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected array $files = [
        'app/Http/Controllers/Controller.php',
        'app/Http/Controllers/FooController.php',
        'app/Models/Bar.php',
        'app/Models/Foo.php',
        'stubs/test.stub',
        'tests/Feature/Http/Controllers/FooControllerTest.php',
    ];

    public function testItCanGenerateControllerFile(): void
    {
        $this->artisan('make:controller', ['name' => 'FooController'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use Hypervel\Http\Request;',
            'class FooController',
        ], 'app/Http/Controllers/FooController.php');

        $this->assertFileNotContains([
            'class FooController extends Controller',
            'public function __invoke(Request $request)',
        ], 'app/Http/Controllers/FooController.php');

        $this->assertFilenameNotExists('tests/Feature/Http/Controllers/FooControllerTest.php');
    }

    public function testItCanGenerateControllerFileWhenBaseControllerExists(): void
    {
        $this->artisan('make:controller', ['name' => 'Controller'])
            ->assertExitCode(0);

        $this->artisan('make:controller', ['name' => 'FooController'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use Hypervel\Http\Request;',
            'class Controller',
        ], 'app/Http/Controllers/Controller.php');

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use Hypervel\Http\Request;',
            'class FooController extends Controller',
        ], 'app/Http/Controllers/FooController.php');

        $this->assertFilenameNotExists('tests/Feature/Http/Controllers/FooControllerTest.php');
    }

    public function testItCanGenerateControllerFileWithInvokableTypeOption(): void
    {
        $this->artisan('make:controller', ['name' => 'FooController', '--type' => 'invokable'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use Hypervel\Http\Request;',
            'class FooController',
            'public function __invoke(Request $request)',
        ], 'app/Http/Controllers/FooController.php');
    }

    public function testItCanGenerateControllerFileWithInvokableOption(): void
    {
        $this->artisan('make:controller', ['name' => 'FooController', '--invokable' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use Hypervel\Http\Request;',
            'class FooController',
            'public function __invoke(Request $request)',
        ], 'app/Http/Controllers/FooController.php');
    }

    public function testItCanGenerateControllerFileWithModelOption(): void
    {
        $input = (new ConsoleInput)->confirm('A App\Models\Foo model does not exist. Do you want to generate it?', false);

        $this->artisan('make:controller', ['name' => 'FooController', '--model' => 'Foo'], input: $input)
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use App\Models\Foo;',
            'public function index()',
            'public function create()',
            'public function store(Request $request)',
            'public function show(Foo $foo)',
            'public function edit(Foo $foo)',
            'public function update(Request $request, Foo $foo)',
            'public function destroy(Foo $foo)',
        ], 'app/Http/Controllers/FooController.php');
    }

    public function testItCanGenerateControllerFileWithModelAndParentOption(): void
    {
        $input = (new ConsoleInput)
            ->confirm('A App\Models\Foo model does not exist. Do you want to generate it?', false)
            ->confirm('A App\Models\Bar model does not exist. Do you want to generate it?', false);

        $this->artisan('make:controller', ['name' => 'FooController', '--model' => 'Bar', '--parent' => 'Foo'], input: $input)
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use App\Models\Bar;',
            'use App\Models\Foo;',
            'public function index(Foo $foo)',
            'public function create(Foo $foo)',
            'public function store(Request $request, Foo $foo)',
            'public function show(Foo $foo, Bar $bar)',
            'public function edit(Foo $foo, Bar $bar)',
            'public function update(Request $request, Foo $foo, Bar $bar)',
            'public function destroy(Foo $foo, Bar $bar)',
        ], 'app/Http/Controllers/FooController.php');
    }

    public function testModelsAreNotOfferedWhenTheControllerDoesNotCompile(): void
    {
        // A model named Request collides with the imported HTTP request, so the controller is invalid PHP.
        $this->artisan('make:controller', ['name' => 'FooController', '--model' => 'Request', '--parent' => 'Foo'])
            ->assertOutputContains('is not valid PHP.')
            ->assertExitCode(1);

        $this->assertFilenameNotExists('app/Models/Foo.php');
        $this->assertFilenameNotExists('app/Models/Request.php');
        $this->assertFilenameNotExists('app/Http/Controllers/FooController.php');
    }

    public function testAParentOrRequestsWithoutAModelIsRejected(): void
    {
        $this->artisan('make:controller', ['name' => 'FooController', '--parent' => 'Foo'])
            ->assertOutputContains('A nested controller needs the model it manages. Pass --model with --parent.')
            ->assertExitCode(1);

        $this->artisan('make:controller', ['name' => 'FooController', '--requests' => true])
            ->assertOutputContains('Form requests are named after the model. Pass --model with --requests.')
            ->assertExitCode(1);

        $this->assertFilenameNotExists('app/Models/Foo.php');
        $this->assertFilenameNotExists('app/Http/Controllers/FooController.php');
    }

    public function testAModelThatCannotBeGeneratedFailsTheCommandBeforeItsRequests(): void
    {
        // The model stub imports the base Model class, so a model named Model does not compile.
        $input = (new ConsoleInput)->confirm('A App\Models\Model model does not exist. Do you want to generate it?', true);

        $this->artisan('make:controller', ['name' => 'FooController', '--model' => 'Model', '--requests' => true], input: $input)
            ->assertExitCode(1);

        $this->assertFilenameNotExists('app/Models/Model.php');
        $this->assertFilenameNotExists('app/Http/Requests/StoreModelRequest.php');
    }

    public function testATestThatCannotBeGeneratedFailsTheCommand(): void
    {
        $stub = base_path('stubs/test.stub');
        (new Filesystem)->ensureDirectoryExists(dirname($stub));
        file_put_contents($stub, '<?php class {');

        $this->artisan('make:controller', ['name' => 'FooController', '--test' => true])
            ->assertOutputContains('was not created.')
            ->assertExitCode(1);

        $this->assertFilenameNotExists('tests/Feature/Http/Controllers/FooControllerTest.php');
    }

    public function testAMalformedModelNameIsRejectedBeforeTheParentModelIsGenerated(): void
    {
        foreach (['Bar;Baz', '123Bar', 'Bar/'] as $model) {
            $this->artisan('make:controller', ['name' => 'FooController', '--model' => $model, '--parent' => 'Foo'])
                ->assertOutputContains("The model name [{$model}] is not a valid class name.")
                ->assertExitCode(1);

            $this->assertFilenameNotExists('app/Models/Foo.php');
            $this->assertFilenameNotExists('app/Http/Controllers/FooController.php');
        }
    }

    public function testItCanGenerateControllerFileWithApiOption(): void
    {
        $this->artisan('make:controller', ['name' => 'FooController', '--api' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use Hypervel\Http\Request;',
            'class FooController',
            'public function index()',
            'public function store(Request $request)',
            'public function update(Request $request, string $id)',
            'public function destroy(string $id)',
        ], 'app/Http/Controllers/FooController.php');

        $this->assertFileNotContains([
            'public function create()',
            'public function edit(string $id)',
        ], 'app/Http/Controllers/FooController.php');
    }

    public function testItCanGenerateControllerFileWithInvokableIgnoresApiOption(): void
    {
        $this->artisan('make:controller', ['name' => 'FooController', '--api' => true, '--invokable' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use Hypervel\Http\Request;',
            'class FooController',
            'public function __invoke(Request $request)',
        ], 'app/Http/Controllers/FooController.php');

        $this->assertFileNotContains([
            'public function index()',
            'public function store(Request $request)',
            'public function update(Request $request, string $id)',
            'public function destroy(string $id)',
        ], 'app/Http/Controllers/FooController.php');
    }

    public function testItCanGenerateControllerFileWithApiAndModelOption(): void
    {
        $input = (new ConsoleInput)->confirm('A App\Models\Foo model does not exist. Do you want to generate it?', false);

        $this->artisan('make:controller', ['name' => 'FooController', '--model' => 'Foo', '--api' => true], input: $input)
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Http\Controllers;',
            'use App\Models\Foo;',
            'public function index()',
            'public function store(Request $request)',
            'public function show(Foo $foo)',
            'public function update(Request $request, Foo $foo)',
            'public function destroy(Foo $foo)',
        ], 'app/Http/Controllers/FooController.php');

        $this->assertFileNotContains([
            'public function create()',
            'public function edit(Foo $foo)',
        ], 'app/Http/Controllers/FooController.php');
    }

    public function testItCanGenerateControllerFileWithTest(): void
    {
        $this->artisan('make:controller', ['name' => 'FooController', '--test' => true])
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Http/Controllers/FooController.php');
        $this->assertFilenameExists('tests/Feature/Http/Controllers/FooControllerTest.php');
    }

    public function testItCanGenerateControllerAndRequestsForAModule(): void
    {
        $module = $this->createTemporaryModule();
        (new Filesystem)->ensureDirectoryExists($module->sourcePath('Models'));

        $this->artisan('make:controller', [
            'name' => 'OrderController',
            '--model' => 'Order',
            '--requests' => true,
            '--module' => $module->name,
        ], input: (new ConsoleInput)->confirm('A Modules\Shop\Models\Order model does not exist. Do you want to generate it?', false))
            ->assertExitCode(0);

        $controller = file_get_contents($module->sourcePath('Http/Controllers/OrderController.php'));
        $this->assertStringContainsString('namespace Modules\Shop\Http\Controllers;', $controller);
        $this->assertStringContainsString('use Modules\Shop\Http\Requests\StoreOrderRequest;', $controller);
        $this->assertStringContainsString('use Modules\Shop\Http\Requests\UpdateOrderRequest;', $controller);
        $this->assertStringContainsString('use Modules\Shop\Models\Order;', $controller);

        $this->assertFileExists($module->sourcePath('Http/Requests/StoreOrderRequest.php'));
        $this->assertFileExists($module->sourcePath('Http/Requests/UpdateOrderRequest.php'));
    }
}
