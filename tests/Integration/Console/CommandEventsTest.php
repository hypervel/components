<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Console\CommandEventsTest;

use Hypervel\Console\Command;
use Hypervel\Console\Events\CommandFinished;
use Hypervel\Console\Events\CommandStarting;
use Hypervel\Contracts\Console\Kernel as ConsoleKernel;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Foundation\Testing\WithConsoleEvents;
use Hypervel\Support\Facades\Event;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class CommandEventsTest extends TestCase
{
    use WithConsoleEvents;

    protected array $log = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->log = [];
    }

    #[DataProvider('foregroundCommandEventsProvider')]
    public function testCommandEventsReceiveParsedInput($callback): void
    {
        $this->app->make(ConsoleKernel::class)->registerCommand(new TestCommand);

        $this->app->make(Dispatcher::class)->listen(function (CommandStarting $event) {
            $this->log[] = 'CommandStarting';
            $this->log[] = $event->input->getArgument('firstname');
            $this->log[] = $event->input->getArgument('lastname');
            $this->log[] = $event->input->getOption('occupation');
        });

        Event::listen(function (CommandFinished $event) {
            $this->log[] = 'CommandFinished';
            $this->log[] = $event->input->getArgument('firstname');
            $this->log[] = $event->input->getArgument('lastname');
            $this->log[] = $event->input->getOption('occupation');
        });

        value($callback, $this);

        $this->assertSame([
            'CommandStarting', 'taylor', 'otwell', 'coding',
            'CommandFinished', 'taylor', 'otwell', 'coding',
        ], $this->log);
    }

    public static function foregroundCommandEventsProvider(): iterable
    {
        yield 'Foreground with array' => [function ($testCase) {
            $testCase->artisan(TestCommand::class, [
                'firstname' => 'taylor',
                'lastname' => 'otwell',
                '--occupation' => 'coding',
            ])->assertSuccessful();
        }];

        yield 'Foreground with string' => [function ($testCase) {
            $testCase->artisan('command-events-test-command taylor otwell --occupation=coding')->assertSuccessful();
        }];
    }

    public function testCommandEventsReceiveParsedInputViaKernelCall(): void
    {
        $events = $this->app->make(Dispatcher::class);

        $events->listen(function (CommandStarting $event) {
            $this->log[] = 'CommandStarting';
            $this->log[] = $event->input->getArgument('firstname');
            $this->log[] = $event->input->getArgument('lastname');
            $this->log[] = $event->input->getOption('occupation');
        });

        $events->listen(function (CommandFinished $event) {
            $this->log[] = 'CommandFinished';
            $this->log[] = $event->input->getArgument('firstname');
            $this->log[] = $event->input->getArgument('lastname');
            $this->log[] = $event->input->getOption('occupation');
        });

        $kernel = $this->app->make(ConsoleKernel::class);
        $kernel->registerCommand(new TestCommand);

        $kernel->call(TestCommand::class, [
            'firstname' => 'taylor',
            'lastname' => 'otwell',
            '--occupation' => 'coding',
        ]);

        $this->assertSame([
            'CommandStarting', 'taylor', 'otwell', 'coding',
            'CommandFinished', 'taylor', 'otwell', 'coding',
        ], $this->log);
    }
}

class TestCommand extends Command
{
    protected ?string $signature = 'command-events-test-command {firstname} {lastname} {--occupation=cook}';

    public function handle(): void
    {
    }
}
