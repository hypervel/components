<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\TestMakeCommand;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\Console\Fixtures\Commands\GeneratorCommandStub;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Tester\CommandTester;

use function str_replace;
use function substr;

class GeneratorCommandTest extends TestCase
{
    use VerifiesDoubles;

    public function testViewPathUsesTheConventionalDirectoryWhenConfiguredPathsAreEmpty(): void
    {
        config(['view.paths' => []]);
        $command = new GeneratorCommandStub;
        $command->setHypervel($this->app);

        $input = Double::for(InputInterface::class)->strict();
        $input->expects('getOption')->times(minimum: 1)
            ->with('module')
            ->returns(null);
        $command->setTestInput($input);

        $this->assertSame(
            $this->app->basePath('resources/views/mail'),
            $command->exposedViewPath('mail'),
        );

        config(['view.paths' => ['/custom/views']]);

        $this->assertSame('/custom/views/mail', $command->exposedViewPath('mail'));
    }

    #[TestWith(['--target-path', '/tmp/custom-path'])]
    #[TestWith(['--target-namespace', 'Custom\Namespace'])]
    public function testRejectsIndependentPathAndNamespaceOverrides(string $option, string $value): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessageIsOrContains($option);

        (void) $this->artisan('make:class', ['name' => 'Example', $option => $value]);
    }

    #[TestWith(['UserController', 'App\UserController'])]
    #[TestWith(['Http/Controllers/UserController', 'App\Http\Controllers\UserController'])]
    #[TestWith(['App\Http\Controllers\Api\V1\UserController', 'App\Http\Controllers\Api\V1\UserController'])]
    public function testPathAndNamespaceComeFromTheSameMapping(string $name, string $class): void
    {
        $command = new GeneratorCommandStub;
        $command->setHypervel($this->app);

        $input = Double::for(InputInterface::class)->strict();
        $input->expects('getOption')->with('module')->returns(null);
        $command->setTestInput($input);

        $this->assertSame($class, $command->exposedQualifyClass($name));
        $this->assertSame(app_path(str_replace('\\', '/', substr($class, 4)) . '.php'), $command->exposedGetPath($class));
    }

    public function testUserProviderModelReturnsNullWhenAuthConfigIsMissing(): void
    {
        $this->app->make('config')->set('auth', []);

        $command = new GeneratorCommandStub;
        $command->setHypervel($this->app);

        $this->assertNull($command->exposedUserProviderModel());
    }

    public function testIsReservedNameReturnsTrueForReservedWords(): void
    {
        $command = new GeneratorCommandStub;

        $this->assertTrue($command->exposedIsReservedName('class'));
        $this->assertTrue($command->exposedIsReservedName('match'));
        $this->assertTrue($command->exposedIsReservedName('enum'));
        $this->assertTrue($command->exposedIsReservedName('yield'));
        $this->assertTrue($command->exposedIsReservedName('__CLASS__'));
    }

    public function testIsReservedNameReturnsFalseForNonReservedWords(): void
    {
        $command = new GeneratorCommandStub;

        $this->assertFalse($command->exposedIsReservedName('User'));
        $this->assertFalse($command->exposedIsReservedName('PostController'));
        $this->assertFalse($command->exposedIsReservedName('MyCustomClass'));
    }

    public function testIsReservedNameIsCaseInsensitive(): void
    {
        $command = new GeneratorCommandStub;

        $this->assertTrue($command->exposedIsReservedName('Class'));
        $this->assertTrue($command->exposedIsReservedName('CLASS'));
        $this->assertTrue($command->exposedIsReservedName('Match'));
        $this->assertTrue($command->exposedIsReservedName('ENUM'));
    }

    public function testSortImportsAlphabeticallySortsUseStatements(): void
    {
        $command = new GeneratorCommandStub;

        $stub = <<<'PHP'
<?php

use Zebra\Foo;
use Apple\Bar;
use Mango\Baz;

class MyClass {}
PHP;

        $expected = <<<'PHP'
<?php

use Apple\Bar;
use Mango\Baz;
use Zebra\Foo;

class MyClass {}
PHP;

        $this->assertSame($expected, $command->exposedSortImports($stub));
    }

    public function testSortImportsLeavesNonImportCodeAlone(): void
    {
        $command = new GeneratorCommandStub;

        $stub = <<<'PHP'
<?php

class MyClass {}
PHP;

        $this->assertSame($stub, $command->exposedSortImports($stub));
    }

    public function testWriteFailureDoesNotCreateMatchingTestOrReportSuccess(): void
    {
        $files = Double::for(Filesystem::class)->strict();
        $files->allows('exists')->returns(false);
        $files->expects('ensureDirectoryExists');
        $files->expects('get')->returns('<?php class DummyClass {}');
        $files->expects('replace')->throws(new RuntimeException('Unable to replace generated file.'));

        $command = new GeneratorCommandStub($files);
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);
        $application->addCommand(new TestMakeCommand);
        $tester = new CommandTester($command);

        try {
            $tester->execute(['name' => 'GeneratedClass', '--test' => true]);
            $this->fail('Expected generated file publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Unable to replace generated file.', $exception->getMessage());
        }

        $this->assertFileDoesNotExist(base_path('tests/Feature/GeneratedClassTest.php'));
        $this->assertStringNotContainsString('created successfully', $tester->getDisplay());
    }

    public function testForcedReplacementPreservesExistingPermissions(): void
    {
        $directory = ParallelTesting::tempDir('GeneratorCommandTestPermissions');
        $path = $directory . '/GeneratedClass.php';
        $files = new Filesystem;
        $files->deleteDirectory($directory);
        $files->ensureDirectoryExists($directory);
        $files->put($path, 'old contents');
        chmod($path, 0640);

        try {
            (new GeneratorCommandStub($files))->exposedReplaceFile($path, 'new contents');

            $this->assertSame('new contents', $files->get($path));
            $this->assertSame(0640, fileperms($path) & 0777);
        } finally {
            $files->deleteDirectory($directory);
        }
    }

    public function testDirectoryCreationFailureSurfacesNamedFilesystemError(): void
    {
        $directory = app_path('GeneratorCommandTestDirectory');
        $blockedPath = $directory . '/blocked';
        $files = new Filesystem;
        $files->deleteDirectory($directory);
        $files->ensureDirectoryExists($directory);
        $files->put($blockedPath, 'not a directory');

        try {
            $command = new GeneratorCommandStub($files);
            $command->setHypervel($this->app);
            $application = new ConsoleApplication;
            $application->addCommand($command);
            $tester = new CommandTester($command);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageIs("Unable to create directory [{$blockedPath}].");
            $tester->execute(['name' => 'GeneratorCommandTestDirectory/blocked/GeneratedClass']);
        } finally {
            $files->deleteDirectory($directory);
        }
    }
}
