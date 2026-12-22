<?php

declare(strict_types=1);

use Hypervel\Contracts\Console\Application as ConsoleApplication;
use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Foundation\Console\ClosureCommand;
use Hypervel\Foundation\Console\Kernel;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Facades\Artisan;
use Symfony\Component\Console\Input\InputInterface;

use function PHPStan\Testing\assertType;

function (ConsoleApplication $console, KernelContract $contract, Kernel $kernel): void {
    $contract->command('contract', function (): void {
        assertType(ClosureCommand::class, $this);
    });

    $kernel->command('kernel', function (): void {
        assertType(ClosureCommand::class, $this);
    });

    $contract->command('static', static fn (): int => 0);
    Artisan::command('status', static fn (): int => 0);

    // Non-list keyed arrays (e.g. from Collection::partition()) are accepted by add* methods.
    $contract->addCommands([1 => 'App\Console\Commands\FirstCommand']);
    $contract->addCommandPaths([2 => '/app/Console/Commands']);
    $contract->addCommandRoutePaths([3 => '/routes/console.php']);
    Artisan::addCommands([1 => 'App\Console\Commands\FirstCommand']);
    Artisan::addCommandPaths([2 => '/app/Console/Commands']);
    Artisan::addCommandRoutePaths([3 => '/routes/console.php']);

    // Console\Application::call() and Kernel::{call,queue}() accept mixed option/argument maps.
    $console->call('cache:clear', ['--tags' => ['users'], 'store' => 'redis']);
    $contract->call('cache:clear', ['--tags' => ['users'], 'store' => 'redis']);
    $contract->queue('cache:clear', ['--tags' => ['users']]);
    Artisan::call('cache:clear', ['--tags' => ['users']]);
    Artisan::queue('cache:clear', ['--tags' => ['users']]);

    // whenCommandLifecycleIsLongerThan() accepts zero-arg callbacks and infers typed handler parameters.
    $contract->whenCommandLifecycleIsLongerThan(1000, static function (): void {
    });
    $contract->whenCommandLifecycleIsLongerThan(1000, static function ($startedAt, $input, $status): void {
        assertType(CarbonImmutable::class, $startedAt);
        assertType(InputInterface::class, $input);
        assertType('int', $status);
    });
    Artisan::whenCommandLifecycleIsLongerThan(1000, static function ($startedAt, $input, $status): void {
        assertType(CarbonImmutable::class, $startedAt);
        assertType(InputInterface::class, $input);
        assertType('int', $status);
    });

    // Public inspection methods are available directly through the contract.
    $contract->findCommand('cache:clear');
    $contract->commandStartedAt();
};
