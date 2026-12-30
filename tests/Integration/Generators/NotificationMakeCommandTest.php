<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Console\NotificationMakeCommand;
use Hypervel\Testing\ConsoleInput;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use RuntimeException;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Tester\CommandTester;

use function dirname;

class NotificationMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;
    use VerifiesDoubles;

    protected $files = [
        'app/Notifications/FooNotification.php',
        'resources/views/foo-notification.blade.php',
        'resources/views/mail/foo-notification.blade.php',
        'tests/Feature/Notifications/FooNotificationTest.php',
    ];

    public function testItCanGenerateNotificationFile(): void
    {
        $this->artisan('make:notification', ['name' => 'FooNotification'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Notifications;',
            'use Hypervel\Notifications\Notification;',
            'class FooNotification extends Notification',
            'return (new MailMessage)',
        ], 'app/Notifications/FooNotification.php');

        $this->assertFilenameNotExists('resources/views/foo-notification.blade.php');
        $this->assertFilenameNotExists('tests/Feature/Notifications/FooNotificationTest.php');
    }

    public function testItCanGenerateNotificationFileWithMarkdownOption(): void
    {
        $this->artisan('make:notification', ['name' => 'FooNotification', '--markdown' => 'foo-notification'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Notifications;',
            'class FooNotification extends Notification',
            "return (new MailMessage)->markdown('foo-notification')",
        ], 'app/Notifications/FooNotification.php');

        $this->assertFileContains([
            '<x-mail::message>',
        ], 'resources/views/foo-notification.blade.php');
    }

    public function testItCanGenerateNotificationFileWithMarkdownOptionWithoutValue(): void
    {
        $this->artisan('make:notification', ['name' => 'FooNotification', '--markdown' => null])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Notifications;',
            'class FooNotification extends Notification',
            "return (new MailMessage)->markdown('mail.foo-notification')",
        ], 'app/Notifications/FooNotification.php');

        $this->assertFileContains([
            '<x-mail::message>',
        ], 'resources/views/mail/foo-notification.blade.php');
    }

    public function testErrorsWillBeDisplayedWhenMarkdownsAlreadyExist(): void
    {
        $existingMarkdownPath = 'resources/views/mail/foo-notification.blade.php';
        $files = $this->app->make('files');
        $files->ensureDirectoryExists(dirname($this->app->basePath($existingMarkdownPath)));
        $files->put(
            $this->app->basePath($existingMarkdownPath),
            '<x-mail::message>My existing markdown</x-mail::message>'
        );

        $this->artisan('make:notification', ['name' => 'FooNotification', '--markdown' => null])
            ->assertOutputContains('already exists.')
            ->assertExitCode(0);

        $this->assertFileContains([
            'class FooNotification extends Notification',
            "return (new MailMessage)->markdown('mail.foo-notification')",
        ], 'app/Notifications/FooNotification.php');
        $this->assertFileContains([
            '<x-mail::message>My existing markdown</x-mail::message>',
        ], $existingMarkdownPath);
    }

    public function testItCanGenerateNotificationFileWithTest(): void
    {
        $this->artisan('make:notification', ['name' => 'FooNotification', '--test' => true])
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Notifications/FooNotification.php');
        $this->assertFilenameNotExists('resources/views/foo-notification.blade.php');
        $this->assertFilenameExists('tests/Feature/Notifications/FooNotificationTest.php');
    }

    public function testItCanGenerateNotificationFileWithNoInitialInput(): void
    {
        $input = (new ConsoleInput)
            ->answer('What should the notification be named?', 'FooNotification')
            ->confirm('Would you like to create a markdown view?', false);

        $this->artisan('make:notification', input: $input)
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Notifications/FooNotification.php');
        $this->assertFilenameDoesNotExists('resources/views/foo-notification.blade.php');
    }

    public function testItCanGenerateNotificationFileWithMarkdownTemplateWithNoInitialInput(): void
    {
        $input = (new ConsoleInput)
            ->answer('What should the notification be named?', 'FooNotification')
            ->confirm('Would you like to create a markdown view?', true)
            ->answer('What should the markdown view be named?', 'foo-notification');

        $this->artisan('make:notification', input: $input)
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Notifications/FooNotification.php');
        $this->assertFilenameExists('resources/views/foo-notification.blade.php');
    }

    public function testMarkdownPublicationFailureDoesNotReportMarkdownSuccess(): void
    {
        $viewPath = resource_path('views/failed-notification.blade.php');
        $files = Double::for(new Filesystem)->passthru();
        $publicationException = new RuntimeException('Unable to publish notification Markdown view.');
        $files->allows('replace')
            ->with($viewPath, Argument::type('string'), null)
            ->throws($publicationException);

        $tester = $this->commandTester(new NotificationMakeCommand($files));

        try {
            $tester->execute(['name' => 'FailedNotification', '--markdown' => 'failed-notification']);
            $this->fail('Expected notification Markdown publication to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame($publicationException, $exception);
        }

        $this->assertStringNotContainsString("Markdown [{$viewPath}] created successfully.", $tester->getDisplay());
        $this->assertFileDoesNotExist($viewPath);
    }

    public function testMarkdownStubReadFailureDoesNotReportMarkdownSuccess(): void
    {
        $stubPath = dirname(__DIR__, 3) . '/src/foundation/src/Console/stubs/markdown.stub';
        $viewPath = resource_path('views/unreadable-notification.blade.php');
        $files = Double::for(new Filesystem)->passthru();
        $readException = new FileNotFoundException("File does not exist at path [{$stubPath}].");
        $files->allows('get')->with($stubPath)->throws($readException);

        $tester = $this->commandTester(new NotificationMakeCommand($files));

        try {
            $tester->execute(['name' => 'UnreadableNotification', '--markdown' => 'unreadable-notification']);
            $this->fail('Expected notification Markdown stub reading to fail.');
        } catch (FileNotFoundException $exception) {
            $this->assertSame($readException, $exception);
        }

        $this->assertStringNotContainsString("Markdown [{$viewPath}] created successfully.", $tester->getDisplay());
        $this->assertFileDoesNotExist($viewPath);
    }

    public function testItCanGenerateNotificationAndMarkdownViewForAModule(): void
    {
        $module = $this->createTemporaryModule();

        $this->artisan('make:notification', [
            'name' => 'OrderPaid',
            '--markdown' => 'mail.orders.paid',
            '--module' => $module->name,
        ])->assertExitCode(0);

        $classPath = $module->sourcePath('Notifications/OrderPaid.php');
        $this->assertFileExists($classPath);
        $contents = file_get_contents($classPath);
        $this->assertStringContainsString('namespace Modules\Shop\Notifications;', $contents);
        $this->assertStringContainsString("markdown('shop::mail.orders.paid')", $contents);
        $this->assertFileExists($module->path('resources/views/mail/orders/paid.blade.php'));
    }

    /**
     * Create a tester for a notification generator command.
     */
    protected function commandTester(NotificationMakeCommand $command): CommandTester
    {
        $command->setHypervel($this->app);
        $application = new ConsoleApplication;
        $application->addCommand($command);

        return new CommandTester($command);
    }
}
