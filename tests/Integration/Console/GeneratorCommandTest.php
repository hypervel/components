<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console;

use Generator;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Testbench\Concerns\InteractsWithPublishedFiles;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

class GeneratorCommandTest extends TestCase
{
    use InteractsWithPublishedFiles;

    protected array $files = [
        'app/Console/Commands/FooCommand.php',
        'resources/views/foo/php.blade.php',
        'tests/Feature/fixtures.php/SomeTest.php',
        'tests/MisplacedTest.php',
        'app/Mail/Envelope.php',
        'stubs/mail.stub',
        'app/View/Components/Component.php',
        'resources/views/components/component.blade.php',
        'database/factories/ClassFactory.php',
        'database/seeders/ClassSeeder.php',
        'app/Http/Requests/StoreClassRequest.php',
        'app/Http/Requests/UpdateClassRequest.php',
        'app/Policies/ClassPolicy.php',
        'app/Policies/PostPolicy.php',
        'app/Listeners/SendReceipt.php',
    ];

    public function testItChopsPhpExtension(): void
    {
        $this->artisan('make:command', ['name' => 'FooCommand.php'])
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Console/Commands/FooCommand.php');

        $this->assertFileContains([
            'class FooCommand extends Command',
        ], 'app/Console/Commands/FooCommand.php');
    }

    public function testItChopsPhpExtensionFromMakeViewCommands(): void
    {
        $this->artisan('make:view', ['name' => 'foo.php'])
            ->assertExitCode(0);

        $this->assertFilenameExists('resources/views/foo/php.blade.php');
    }

    public function testItOnlyChopsPhpExtensionFromFilename(): void
    {
        // The path in the error confirms that the generator preserved the directory's .php suffix.
        $this->artisan('make:test', ['name' => 'fixtures.php/SomeTest'])
            ->assertOutputContains('fixtures.php/SomeTest.php] is not valid PHP')
            ->assertExitCode(1);

        $this->assertFilenameNotExists('tests/Feature/fixtures.php/SomeTest.php');
    }

    #[TestWith(['make:policy', 'PostPolicy', '--model', 'make:model', 'app/Policies/PostPolicy.php'])]
    #[TestWith(['make:listener', 'SendReceipt', '--event', 'make:event', 'app/Listeners/SendReceipt.php'])]
    public function testRejectsMissingReferencesBeforeWriting(string $command, string $name, string $option, string $generator, string $path): void
    {
        $this->artisan($command, ['name' => $name, $option => 'Missing'])
            ->assertFailed()
            ->assertOutputContains("Run {$generator} first.");

        $this->assertFilenameNotExists($path);
    }

    public function testRejectsParentDirectoriesBeforeWriting(): void
    {
        $this->artisan('make:test', ['name' => '../MisplacedTest'])
            ->assertOutputContains('parent directory segments')
            ->assertFailed();

        $this->assertFilenameNotExists('tests/MisplacedTest.php');
    }

    #[DataProvider('reservedNamesDataProvider')]
    public function testItCannotGenerateClassUsingReservedName(string $given): void
    {
        $path = 'app/Console/Commands/' . $given . '.php';
        $this->files[] = $path;

        $this->artisan('make:command', ['name' => $given])
            ->assertOutputContains("{$given}.php] is not valid PHP")
            ->assertExitCode(1);

        $this->assertFilenameNotExists($path);
    }

    /**
     * Provide reserved class names.
     */
    public static function reservedNamesDataProvider(): Generator
    {
        yield ['__halt_compiler'];
        yield ['__HALT_COMPILER'];
        yield ['array'];
        yield ['ARRAY'];
        yield ['__class__'];
        yield ['__CLASS__'];
        yield ['Match'];
        yield ['yield'];
        yield ['String'];
    }

    public function testItDoesNotGenerateCompanionFilesForReservedName(): void
    {
        $this->artisan('make:model', ['name' => 'Class', '--all' => true, '--force' => true])
            ->assertOutputContains('Class.php] is not valid PHP')
            ->assertExitCode(1);

        $this->assertFilenameNotExists('database/factories/ClassFactory.php');
        $this->assertFilenameNotExists('database/seeders/ClassSeeder.php');
        $this->assertFilenameNotExists('app/Http/Requests/StoreClassRequest.php');
        $this->assertFilenameNotExists('app/Http/Requests/UpdateClassRequest.php');
        $this->assertFilenameNotExists('app/Policies/ClassPolicy.php');
        $this->assertMigrationFileNotExists('create_classes_table.php');
    }

    public function testItCanGenerateClassNamedLikeAnAliasedImport(): void
    {
        $files = new Filesystem;
        $files->ensureDirectoryExists($this->app->basePath('stubs'));
        $files->put($this->app->basePath('stubs/mail.stub'), <<<'PHP'
            <?php

            namespace {{ namespace }};

            use Hypervel\Mail\Mailable;
            use Hypervel\Mail\Mailables\Envelope as MailEnvelope;

            class {{ class }} extends Mailable
            {
                public function envelope(): MailEnvelope
                {
                    return new MailEnvelope(subject: 'Envelope');
                }
            }
            PHP);

        $this->artisan('make:mail', ['name' => 'Envelope'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'use Hypervel\Mail\Mailables\Envelope as MailEnvelope;',
            'class Envelope extends Mailable',
        ], 'app/Mail/Envelope.php');
    }

    public function testForceDoesNotReplaceFilesForClassNamedLikeAnImportedClass(): void
    {
        $files = new Filesystem;
        $files->ensureDirectoryExists($this->app->basePath('app/View/Components'));
        $files->ensureDirectoryExists($this->app->resourcePath('views/components'));
        $files->put($this->app->basePath('app/View/Components/Component.php'), 'existing class');
        $files->put($this->app->resourcePath('views/components/component.blade.php'), 'existing view');

        $this->artisan('make:component', ['name' => 'Component', '--force' => true])
            ->assertOutputContains('The generated file [app/View/Components/Component.php] is not valid PHP.')
            ->assertOutputContains('App\View\Components\Component')
            ->assertExitCode(1);

        $this->assertStringEqualsFile($this->app->basePath('app/View/Components/Component.php'), 'existing class');
        $this->assertStringEqualsFile($this->app->resourcePath('views/components/component.blade.php'), 'existing view');
    }
}
