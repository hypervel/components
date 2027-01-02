<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console;

use Closure;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\StubPublishCommand;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Testbench\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Finder\Exception\DirectoryNotFoundException;

use function dirname;

class StubPublishCommandTest extends TestCase
{
    use VerifiesDoubles;

    private const string SOURCE = __DIR__ . '/../../../Console/Fixtures/class.stub';

    protected Filesystem $filesystem;

    protected string $stubsPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->stubsPath = $this->app->basePath('stubs');
        $this->removePublishedStubsPath();
    }

    protected function tearDown(): void
    {
        $this->removePublishedStubsPath();

        parent::tearDown();
    }

    public function testItPublishesStubs(): void
    {
        $this->artisan('stub:publish')
            ->assertOutputContains('Stubs published:')
            ->assertSuccessful();

        $this->assertSame(
            $this->filesystem->get(dirname((new ReflectionClass(StubPublishCommand::class))->getFileName()) . '/stubs/class.stub'),
            $this->filesystem->get($this->stubsPath . '/class.stub')
        );
    }

    public function testItPublishesModuleAndControllerStubs(): void
    {
        $this->artisan('stub:publish')
            ->assertSuccessful();

        $this->assertFileExists($this->stubsPath . '/module.composer.stub');
        $this->assertSame([$this->stubsPath . '/controller.stub'], $this->filesystem->glob($this->stubsPath . '/controller*.stub'));
    }

    public function testConflictingStubNamesFailBeforeWritingEvenWithForce(): void
    {
        $this->app->make(ProviderRegistrations::class)->registerStubDirectory(dirname(self::SOURCE));

        $this->artisan('stub:publish', ['--force' => true])
            ->assertExitCode(1)
            ->assertOutputContains('stubs/class.stub')
            ->assertOutputContains('Fixtures/class.stub');
        $this->assertDirectoryDoesNotExist($this->stubsPath);
    }

    public function testExistingDoesNotCreateTheStubsDirectory(): void
    {
        $this->artisan('stub:publish', ['--existing' => true])
            ->assertSuccessful()
            ->assertOutputContains('Stubs published: 0');

        $this->assertDirectoryDoesNotExist($this->stubsPath);
    }

    public function testMissingRegisteredSourceFailsEvenWhenDestinationWouldBeSkipped(): void
    {
        $this->app->make(ProviderRegistrations::class)->registerStubDirectory($this->app->basePath('missing-stubs'));

        $this->expectException(DirectoryNotFoundException::class);
        $this->expectExceptionMessageIsOrContains('missing-stubs');

        (void) $this->artisan('stub:publish', ['--existing' => true]);
    }

    public function testItDoesNotOverwriteExistingStubsWithoutForce(): void
    {
        $this->filesystem->ensureDirectoryExists($this->stubsPath);
        $destination = $this->stubsPath . '/class.stub';
        $this->filesystem->put($destination, 'existing contents');

        $this->artisan('stub:publish')->assertSuccessful();

        $this->assertSame('existing contents', $this->filesystem->get($destination));
    }

    public function testForcedPublicationPreservesExistingPermissions(): void
    {
        $this->filesystem->ensureDirectoryExists($this->stubsPath);
        $destination = $this->stubsPath . '/class.stub';
        $this->filesystem->put($destination, 'existing contents');
        chmod($destination, 0640);

        $this->artisan('stub:publish', ['--force' => true])->assertSuccessful();

        $this->assertNotSame('existing contents', $this->filesystem->get($destination));
        $this->assertSame(0640, fileperms($destination) & 0777);
    }

    public function testDirectoryCreationFailureSurfacesNamedFilesystemError(): void
    {
        $this->filesystem->put($this->stubsPath, 'not a directory');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs("Unable to create directory [{$this->stubsPath}].");

        (void) $this->artisan('stub:publish');
    }

    public function testSourceReadFailurePreservesExistingDestinationAndReportsNoSuccess(): void
    {
        $this->filesystem->ensureDirectoryExists($this->stubsPath);
        $destination = $this->stubsPath . '/class.stub';
        $this->filesystem->put($destination, 'existing contents');

        $files = Double::for(new Filesystem)->passthru();
        $readException = new FileNotFoundException('Missing stub.');
        $files->expects('copy')->with(self::SOURCE, Argument::type('string'))->throws($readException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester();

        try {
            $tester->execute(['--force' => true]);
            $this->fail('Expected stub source reading to fail.');
        } catch (FileNotFoundException $exception) {
            $this->assertSame($readException, $exception);
        }

        $this->assertSame('existing contents', $this->filesystem->get($destination));
        $this->assertStringNotContainsString('Stubs published:', $tester->getDisplay());
    }

    public function testReplacementFailurePreservesExistingDestinationAndReportsNoSuccess(): void
    {
        $this->filesystem->ensureDirectoryExists($this->stubsPath);
        $destination = $this->stubsPath . '/class.stub';
        $this->filesystem->put($destination, 'existing contents');
        chmod($destination, 0640);

        $files = Double::for(new Filesystem)->passthru();
        $publicationException = new RuntimeException('Unable to publish stub.');
        $files->expects('replaceUsing')
            ->with($destination, Argument::type(Closure::class), 0640)
            ->throws($publicationException);
        $this->app->instance('files', $files);
        $tester = $this->commandTester();

        try {
            $tester->execute(['--force' => true]);
            $this->fail('Expected stub publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationException, $exception);
        }

        $this->assertSame('existing contents', $this->filesystem->get($destination));
        $this->assertSame(0640, fileperms($destination) & 0777);
        $this->assertStringNotContainsString('Stubs published:', $tester->getDisplay());
    }

    /**
     * Create a tester for the stub publisher.
     */
    protected function commandTester(): CommandTester
    {
        $registrations = new ProviderRegistrations;
        $registrations->registerStubDirectory(dirname(self::SOURCE));
        $this->app->instance(ProviderRegistrations::class, $registrations);
        $command = new StubPublishCommand;
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);

        return new CommandTester($command);
    }

    /**
     * Remove the published stubs path.
     */
    protected function removePublishedStubsPath(): void
    {
        if ($this->filesystem->isFile($this->stubsPath)) {
            $this->filesystem->delete($this->stubsPath);

            return;
        }

        $this->filesystem->deleteDirectory($this->stubsPath);
    }
}
