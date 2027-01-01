<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\MailMakeCommand;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Tester\CommandTester;

use function dirname;

class MailMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;
    use VerifiesDoubles;

    protected array $files = [
        'app/Mail/*.php',
        'resources/views/foo-mail.blade.php',
        'resources/views/mail/*.blade.php',
        'tests/Feature/Mail/*.php',
    ];

    public function testItCanGenerateMailFile(): void
    {
        $this->artisan('make:mail', ['name' => 'FooMail'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Mail;',
            'use Hypervel\Mail\Mailable;',
            'class FooMail extends Mailable',
            'throw new \LogicException(',
        ], 'app/Mail/FooMail.php');

        $this->assertFilenameNotExists('resources/views/foo-mail.blade.php');
        $this->assertFilenameNotExists('tests/Feature/Mail/FooMailTest.php');
    }

    public function testItCanGenerateMailFileWithMarkdownOption(): void
    {
        $this->artisan('make:mail', ['name' => 'FooMail', '--markdown' => 'foo-mail'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Mail;',
            'use Hypervel\Mail\Mailable;',
            'class FooMail extends Mailable',
            'return new Content(',
            "markdown: 'foo-mail',",
        ], 'app/Mail/FooMail.php');

        $this->assertFileContains([
            '<x-mail::message>',
            "throw new \\LogicException('Mail content is not implemented.')",
            '</x-mail::message>',
        ], 'resources/views/foo-mail.blade.php');
    }

    public function testExistingMarkdownViewIsReused(): void
    {
        $existingMarkdownPath = 'resources/views/existing-markdown.blade.php';
        $this->app->make('files')
            ->put(
                $this->app->basePath($existingMarkdownPath),
                '<x-mail::message>My existing markdown</x-mail::message>'
            );
        $this->artisan('make:mail', ['name' => 'FooMail', '--markdown' => 'existing-markdown'])
            ->assertOutputContains('Using existing View')
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Mail;',
            'use Hypervel\Mail\Mailable;',
            'class FooMail extends Mailable',
            'return new Content(',
            "markdown: 'existing-markdown',",
        ], 'app/Mail/FooMail.php');
        $this->assertFileContains([
            '<x-mail::message>',
            'My existing markdown',
            '</x-mail::message>',
        ], $existingMarkdownPath);
    }

    public function testItCanGenerateMailFileWithViewOption(): void
    {
        $this->artisan('make:mail', ['name' => 'FooMail', '--view' => 'foo-mail'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Mail;',
            'use Hypervel\Mail\Mailable;',
            'class FooMail extends Mailable',
            'return new Content(',
            "view: 'foo-mail',",
        ], 'app/Mail/FooMail.php');

        $this->assertFilenameExists('resources/views/foo-mail.blade.php');
    }

    public function testExistingViewIsReused(): void
    {
        $existingViewPath = 'resources/views/existing-template.blade.php';
        $this->app->make('files')
            ->put(
                $this->app->basePath($existingViewPath),
                '<div>My existing template</div>'
            );
        $this->artisan('make:mail', ['name' => 'FooMail', '--view' => 'existing-template'])
            ->assertOutputContains('Using existing View')
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Mail;',
            'use Hypervel\Mail\Mailable;',
            'class FooMail extends Mailable',
            'return new Content(',
            "view: 'existing-template',",
        ], 'app/Mail/FooMail.php');
        $this->assertFilenameExists($existingViewPath);
        $this->assertFileContains([
            '<div>My existing template</div>',
        ], $existingViewPath);
    }

    #[DataProvider('mailStubOptions')]
    public function testItCanGenerateMailFileNamedAttachment(array $options): void
    {
        $this->artisan('make:mail', ['name' => 'Attachment', ...$options])
            ->assertExitCode(0);

        $this->assertPhpFileCompiles('app/Mail/Attachment.php');
    }

    /**
     * Provide the options that select each mail stub.
     */
    public static function mailStubOptions(): array
    {
        return [
            'mail' => [[]],
            'markdown mail' => [['--markdown' => 'mail.attachment']],
            'view mail' => [['--view' => 'mail.attachment']],
        ];
    }

    public function testItCanGenerateMailFileWithTest(): void
    {
        $this->artisan('make:mail', ['name' => 'FooMail', '--test' => true])
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Mail/FooMail.php');
        $this->assertFilenameNotExists('resources/views/foo-mail.blade.php');
        $this->assertFilenameExists('tests/Feature/Mail/FooMailTest.php');
    }

    public function testItCanGenerateMailWithNoInitialInput(): void
    {
        $input = (new ConsoleInput)
            ->answer('What should the mailable be named?', 'FooMail')
            ->answer('Would you like to create a view?', 'none');

        $this->artisan('make:mail', input: $input)
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Mail/FooMail.php');
        $this->assertFilenameNotExists('resources/views/mail/foo-mail.blade.php');
    }

    public function testItCanGenerateMailWithViewWithNoInitialInput(): void
    {
        $input = (new ConsoleInput)
            ->answer('What should the mailable be named?', 'MyFooMail')
            ->answer('Would you like to create a view?', 'view');

        $this->artisan('make:mail', input: $input)
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Mail/MyFooMail.php');
        $this->assertFilenameExists('resources/views/mail/my-foo-mail.blade.php');
    }

    public function testItCanGenerateMailWithMarkdownViewWithNoInitialInput(): void
    {
        $input = (new ConsoleInput)
            ->answer('What should the mailable be named?', 'FooMail')
            ->answer('Would you like to create a view?', 'markdown');

        $this->artisan('make:mail', input: $input)
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Mail/FooMail.php');
        $this->assertFilenameExists('resources/views/mail/foo-mail.blade.php');
    }

    public function testViewPublicationFailureDoesNotReportViewSuccess(): void
    {
        $viewPath = resource_path('views/failed-mail.blade.php');
        $files = Double::for(new Filesystem)->passthru();
        $publicationException = new RuntimeException('Unable to publish mail view.');
        $files->allows('replace')
            ->with($viewPath, Argument::type('string'), null)
            ->throws($publicationException);

        $tester = $this->commandTester(new MailMakeCommand($files));

        try {
            $tester->execute(['name' => 'FailedMail', '--view' => 'failed-mail']);
            $this->fail('Expected mail view publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationException, $exception);
        }

        $this->assertStringNotContainsString("View [{$viewPath}] created successfully.", $tester->getDisplay());
        $this->assertFileDoesNotExist($viewPath);
    }

    public function testMarkdownStubReadFailureDoesNotReportMarkdownSuccess(): void
    {
        $stubPath = dirname(__DIR__, 3) . '/src/foundation/src/Console/stubs/markdown.stub';
        $viewPath = resource_path('views/failed-markdown.blade.php');
        $files = Double::for(new Filesystem)->passthru();
        $readException = new FileNotFoundException("File does not exist at path [{$stubPath}].");
        $files->allows('get')->with($stubPath)->throws($readException);

        $tester = $this->commandTester(new MailMakeCommand($files));

        try {
            $tester->execute(['name' => 'FailedMarkdown', '--markdown' => 'failed-markdown']);
            $this->fail('Expected mail Markdown stub reading to fail.');
        } catch (FileNotFoundException $exception) {
            $this->assertSame($readException, $exception);
        }

        $this->assertStringNotContainsString("Markdown view [{$viewPath}] created successfully.", $tester->getDisplay());
        $this->assertFileDoesNotExist($viewPath);
    }

    public function testItCanGenerateMailAndMarkdownViewForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:mail', [
            'name' => 'OrderShipped',
            '--markdown' => 'mail.orders.shipped',
            '--module' => $module->name,
        ])->assertExitCode(0);

        $classPath = $module->sourcePath('Mail/OrderShipped.php');
        $this->assertFileExists($classPath);
        $contents = file_get_contents($classPath);
        $this->assertStringContainsString('namespace Modules\Shop\Mail;', $contents);
        $this->assertStringContainsString("markdown: 'shop::mail.orders.shipped',", $contents);
        $this->assertFileExists($module->path('resources/views/mail/orders/shipped.blade.php'));
    }

    /**
     * Create a tester for a mail generator command.
     */
    protected function commandTester(MailMakeCommand $command): CommandTester
    {
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);

        return new CommandTester($command);
    }
}
