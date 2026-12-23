<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Foundation\Console;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Console\ClosureCommand;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Testbench\TestCase;

class ClosureCommandTest extends TestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        Artisan::command('inspire', function () {
            $this->comment('We must ship. - Taylor Otwell');
        })->purpose('Display an inspiring quote');

        Artisan::command('greet {name}', function (string $name) {
            $this->info("Hello, {$name}!");
        })->describe('Greet a user by name');
    }

    public function testItCanRunClosureCommand(): void
    {
        $this->artisan('inspire')->expectsOutput('We must ship. - Taylor Otwell');
    }

    public function testStaticCommandReceivesArguments(): void
    {
        Artisan::command('status {code}', static fn (string $code): int => (int) $code);

        $this->artisan('status', ['code' => '3'])->assertExitCode(3);
    }

    public function testPurposeSetsDescription(): void
    {
        $command = new ClosureCommand('test:purpose', function () {});
        $command->purpose('A purpose description');

        $this->assertSame('A purpose description', $command->getDescription());
    }

    public function testDescribeSetsDescription(): void
    {
        $command = new ClosureCommand('test:describe', function () {});
        $command->describe('A describe description');

        $this->assertSame('A describe description', $command->getDescription());
    }

    public function testPurposeAndDescribeAreEquivalent(): void
    {
        $commandA = new ClosureCommand('test:a', function () {});
        $commandA->purpose('Same description');

        $commandB = new ClosureCommand('test:b', function () {});
        $commandB->describe('Same description');

        $this->assertSame($commandA->getDescription(), $commandB->getDescription());
    }

    public function testClosureCommandReceivesArguments(): void
    {
        $this->artisan('greet', ['name' => 'Taylor'])->expectsOutput('Hello, Taylor!');
    }
}
