<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;

class ListenerMakeCommandTest extends TestCase
{
    use CreatesTemporaryModules;

    protected $files = [
        'app/Events/FooListenerCreated.php',
        'app/Listeners/FooListener.php',
        'tests/Feature/Listeners/FooListenerTest.php',
    ];

    public function testItCanGenerateListenerFile(): void
    {
        $this->artisan('make:listener', ['name' => 'FooListener'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Listeners;',
            'class FooListener',
            'public function handle(object $event)',
        ], 'app/Listeners/FooListener.php');

        $this->assertFileNotContains([
            'class FooListener implements ShouldQueue',
        ], 'app/Listeners/FooListener.php');
    }

    public function testItCanGenerateListenerFileForEvent(): void
    {
        $this->artisan('make:event', ['name' => 'FooListenerCreated'])->assertSuccessful();
        $this->artisan('make:listener', ['name' => 'FooListener', '--event' => 'FooListenerCreated'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Listeners;',
            'use App\Events\FooListenerCreated;',
            'class FooListener',
            'public function handle(FooListenerCreated $event)',
        ], 'app/Listeners/FooListener.php');
    }

    public function testExternalEventInterfaceResolvesWithOrWithoutLeadingBackslash(): void
    {
        foreach (['Psr\EventDispatcher\StoppableEventInterface', '\Psr\EventDispatcher\StoppableEventInterface'] as $event) {
            $this->artisan('make:listener', ['name' => 'FooListener', '--event' => $event, '--force' => true])
                ->assertSuccessful();

            $this->assertFileContains(['use Psr\EventDispatcher\StoppableEventInterface;'], 'app/Listeners/FooListener.php');
        }
    }

    public function testItCanGenerateListenerFileForHypervelEvent(): void
    {
        $this->artisan('make:listener', ['name' => 'FooListener', '--event' => 'Hypervel\Auth\Events\Login'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Listeners;',
            'use Hypervel\Auth\Events\Login;',
            'class FooListener',
            'public function handle(Login $event)',
        ], 'app/Listeners/FooListener.php');
    }

    public function testItCanGenerateQueuedListenerFile(): void
    {
        $this->artisan('make:listener', ['name' => 'FooListener', '--queued' => true])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Listeners;',
            'use Hypervel\Contracts\Queue\ShouldQueue;',
            'use Hypervel\Queue\InteractsWithQueue;',
            'class FooListener implements ShouldQueue',
            'public function handle(object $event)',
        ], 'app/Listeners/FooListener.php');
    }

    public function testItCanGenerateQueuedListenerFileForEvent(): void
    {
        $this->artisan('make:event', ['name' => 'FooListenerCreated'])->assertSuccessful();
        $this->artisan('make:listener', ['name' => 'FooListener', '--queued' => true, '--event' => 'FooListenerCreated'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Listeners;',
            'use App\Events\FooListenerCreated;',
            'use Hypervel\Contracts\Queue\ShouldQueue;',
            'use Hypervel\Queue\InteractsWithQueue;',
            'class FooListener implements ShouldQueue',
            'public function handle(FooListenerCreated $event)',
        ], 'app/Listeners/FooListener.php');
    }

    public function testItCanGenerateQueuedListenerFileForHypervelEvent(): void
    {
        $this->artisan('make:listener', ['name' => 'FooListener', '--queued' => true, '--event' => 'Hypervel\Auth\Events\Login'])
            ->assertExitCode(0);

        $this->assertFileContains([
            'namespace App\Listeners;',
            'use Hypervel\Auth\Events\Login;',
            'use Hypervel\Contracts\Queue\ShouldQueue;',
            'use Hypervel\Queue\InteractsWithQueue;',
            'class FooListener implements ShouldQueue',
            'public function handle(Login $event)',
        ], 'app/Listeners/FooListener.php');
    }

    public function testItCanGenerateListenerFileWithTest(): void
    {
        $this->artisan('make:listener', ['name' => 'FooListener', '--test' => true])
            ->assertExitCode(0);

        $this->assertFilenameExists('app/Listeners/FooListener.php');
        $this->assertFilenameExists('tests/Feature/Listeners/FooListenerTest.php');
    }

    public function testAnExistingFileIsKeptEvenWhenItsClassCannotBeLoaded(): void
    {
        $this->app->make('files')->put($this->app->basePath('app/Listeners/FooListener.php'), '<?php // work in progress');

        $this->artisan('make:listener', ['name' => 'FooListener'])
            ->assertOutputContains('already exists.');

        $this->assertFileContains(['<?php // work in progress'], 'app/Listeners/FooListener.php');
    }

    public function testABlankEventFailsWithoutWritingTheListener(): void
    {
        $this->artisan('make:listener', ['name' => 'FooListener', '--event' => ''])
            ->assertFailed()
            ->assertOutputContains('The --event option requires a value.');

        $this->assertFilenameNotExists('app/Listeners/FooListener.php');
    }

    public function testItCanGenerateListenerFileForAModule(): void
    {
        $module = $this->createTemporaryModule();
        $this->artisan('make:event', ['name' => 'OrderPlaced', '--module' => $module->name])->assertSuccessful();

        $this->artisan('make:listener', [
            'name' => 'SendReceipt',
            '--event' => 'OrderPlaced',
            '--module' => $module->name,
        ])->assertExitCode(0);

        $path = $module->sourcePath('Listeners/SendReceipt.php');
        $this->assertFileExists($path);
        $contents = file_get_contents($path);
        $this->assertStringContainsString('namespace Modules\Shop\Listeners;', $contents);
        $this->assertStringContainsString('use Modules\Shop\Events\OrderPlaced;', $contents);
    }
}
