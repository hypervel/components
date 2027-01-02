<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console;

use Closure;
use Hypervel\Console\Command;
use Hypervel\Console\GeneratorCommand;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Modules\ModuleRegistry;
use Hypervel\Testbench\TestCase;
use Hypervel\Tests\Foundation\Fixtures\ModuleFixtures;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;
use InvalidArgumentException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Tester\CommandTester;

use function dirname;

class GeneratorCommandModuleTest extends TestCase
{
    use CreatesTemporaryModules;

    public function testGeneratesUnderModulePathAndNamespace(): void
    {
        $module = $this->createTemporaryModule();

        $tester = $this->executeGenerator(['name' => 'OrderService', '--module' => $module->name]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $path = $module->sourcePath('Services/OrderService.php');

        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertStringContainsString('namespace Modules\Shop\Services;', $contents);
        $this->assertStringContainsString('class OrderService', $contents);
    }

    public function testShortModuleOptionTargetsModule(): void
    {
        $module = $this->createTemporaryModule();

        $tester = $this->executeGenerator(['name' => 'CartService', '-M' => $module->name]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $path = $module->sourcePath('Services/CartService.php');

        $this->assertFileExists($path);
        $this->assertStringContainsString('namespace Modules\Shop\Services;', file_get_contents($path));
    }

    public function testConflictingModuleFailsBeforeWriting(): void
    {
        $module = $this->createTemporaryModule();

        $tester = $this->executeGenerator(['name' => 'Modules\Shop\Services\Cart', '--module' => 'billing']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('belongs to module [shop]', $tester->getDisplay());
        $this->assertFileDoesNotExist($module->sourcePath('Services/Cart.php'));
    }

    public function testUnknownModuleThrows(): void
    {
        $this->createTemporaryModule();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Module [missing] is not installed.');

        $this->executeGenerator(['name' => 'OrderService', '--module' => 'missing']);
    }

    public function testVendorInstalledModuleThrows(): void
    {
        $this->app->instance(ModuleRegistry::class, ModuleFixtures::registry(['blog'], vendor: ['blog']));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Module [blog] is installed as a vendor package. This command only works with the application's own modules.");

        $this->executeGenerator(['name' => 'OrderService', '--module' => 'blog']);
    }

    public function testFullClassSelectsItsModuleWithoutAnOption(): void
    {
        $module = $this->createTemporaryModule();

        $tester = $this->executeGenerator(['name' => 'Modules\Shop\Services\OrderService']);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $this->assertStringContainsString('namespace Modules\Shop\Services;', file_get_contents($module->sourcePath('Services/OrderService.php')));
    }

    public function testModuleDiscoveryHelpersReadFromSelectedModule(): void
    {
        $module = $this->createTemporaryModule();
        $files = new Filesystem;
        $files->ensureDirectoryExists($module->sourcePath('Models'));
        $files->ensureDirectoryExists($module->sourcePath('Events'));
        $files->put($module->sourcePath('Models/Product.php'), "<?php\n");
        $files->put($module->sourcePath('Events/OrderPlaced.php'), "<?php\n");

        $command = new InspectingModuleGeneratorCommandStub($files);
        $command->setHypervel($this->app);

        $application = new ConsoleApplication;
        $application->addCommand($command);

        $tester = new CommandTester($command);
        $tester->execute(['name' => 'OrderService', '--module' => $module->name]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame('Modules\Shop\Models\Product', $command->inspectedModel);
        $this->assertSame(['Product'], $command->inspectedModels);
        $this->assertSame(['OrderPlaced'], $command->inspectedEvents);
        $this->assertSame($module->path('resources/views/orders/show.blade.php'), $command->inspectedViewPath);
    }

    public function testForwardsModuleOptionThroughNestedCalls(): void
    {
        $module = $this->createTemporaryModule();

        $receivedByCall = null;
        $receivedByCallSilently = null;
        $receivedExplicit = null;
        $receivedShortExplicit = null;
        $plainCalled = false;

        $moduleAware = new RecordingModuleAwareCommand(function (?string $value) use (&$receivedByCall): void {
            $receivedByCall = $value;
        }, 'test:module-aware');

        $moduleAwareSilent = new RecordingModuleAwareCommand(function (?string $value) use (&$receivedByCallSilently): void {
            $receivedByCallSilently = $value;
        }, 'test:module-aware-silent');

        $moduleAwareExplicit = new RecordingModuleAwareCommand(function (?string $value) use (&$receivedExplicit): void {
            $receivedExplicit = $value;
        }, 'test:module-aware-explicit');

        $moduleAwareShortExplicit = new RecordingModuleAwareCommand(function (?string $value) use (&$receivedShortExplicit): void {
            $receivedShortExplicit = $value;
        }, 'test:module-aware-short');

        $plain = new PlainSubCommand(function () use (&$plainCalled): void {
            $plainCalled = true;
        });

        $parent = new ForwardingGeneratorCommandStub(new Filesystem);
        $parent->setHypervel($this->app);

        $application = new ConsoleApplication;
        foreach ([$parent, $moduleAware, $moduleAwareSilent, $moduleAwareExplicit, $moduleAwareShortExplicit, $plain] as $command) {
            $command->setHypervel($this->app);
            $application->addCommand($command);
        }

        $tester = new CommandTester($parent);
        $tester->execute(['name' => 'OrderService', '--module' => $module->name]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame($module->name, $receivedByCall);
        $this->assertSame($module->name, $receivedByCallSilently);
        $this->assertSame('other', $receivedExplicit);
        $this->assertSame('short', $receivedShortExplicit);
        $this->assertTrue($plainCalled);
    }

    /**
     * Execute the test generator command with the given arguments.
     *
     * @param array<string, mixed> $input
     */
    protected function executeGenerator(array $input): CommandTester
    {
        $command = new ModuleGeneratorCommandStub(new Filesystem);
        $command->setHypervel($this->app);

        $application = new ConsoleApplication;
        $application->addCommand($command);

        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }
}

class ModuleGeneratorCommandStub extends GeneratorCommand
{
    protected ?string $name = 'make:module-stub';

    protected string $type = 'Service';

    protected function getStub(): string
    {
        return dirname(__DIR__, 2) . '/src/foundation/src/Console/stubs/class.stub';
    }

    protected function getDefaultNamespace(string $rootNamespace): string
    {
        return $rootNamespace . '\Services';
    }
}

final class InspectingModuleGeneratorCommandStub extends ModuleGeneratorCommandStub
{
    public ?string $inspectedModel = null;

    /** @var array<int, string> */
    public array $inspectedModels = [];

    /** @var array<int, string> */
    public array $inspectedEvents = [];

    public ?string $inspectedViewPath = null;

    protected function generate(): void
    {
        parent::generate();

        $this->inspectedModel = $this->qualifyModel('Product');
        $this->inspectedModels = $this->findAvailableModels();
        $this->inspectedEvents = $this->possibleEvents();
        $this->inspectedViewPath = $this->viewPath('orders.show') . '.blade.php';
    }
}

class ForwardingGeneratorCommandStub extends ModuleGeneratorCommandStub
{
    protected ?string $name = 'make:forwarding-stub';

    protected function generate(): void
    {
        parent::generate();

        $this->call('test:module-aware');
        $this->callSilently('test:module-aware-silent');
        $this->call('test:module-aware-explicit', ['--module' => 'other']);
        $this->call('test:module-aware-short', ['-M' => 'short']);
        $this->call('test:plain-sub');
    }
}

class RecordingModuleAwareCommand extends Command
{
    /**
     * @param Closure(?string): void $onHandle
     */
    public function __construct(
        protected Closure $onHandle,
        string $name,
    ) {
        $this->name = $name;

        parent::__construct();
    }

    public function handle(): int
    {
        ($this->onHandle)($this->option('module'));

        return self::SUCCESS;
    }

    protected function getOptions(): array
    {
        return [
            ['module', 'M', InputOption::VALUE_REQUIRED, 'Target module'],
        ];
    }
}

class PlainSubCommand extends Command
{
    protected ?string $name = 'test:plain-sub';

    /**
     * @param Closure(): void $onHandle
     */
    public function __construct(
        protected Closure $onHandle,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        ($this->onHandle)();

        return self::SUCCESS;
    }
}
