<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Console;

use Carbon\CarbonInterval;
use Closure;
use DateTimeInterface;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Foundation\Bus\PendingDispatch;
use Hypervel\Foundation\Console\ClosureCommand;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\CarbonImmutable;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

interface Kernel
{
    /**
     * Handle an incoming console command.
     */
    public function handle(InputInterface $input, ?OutputInterface $output = null): int;

    /**
     * Bootstrap the application for artisan commands.
     */
    public function bootstrap(): void;

    /**
     * Resolve a console schedule instance.
     */
    public function resolveConsoleSchedule(): Schedule;

    /**
     * Register a Closure based command with the application.
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function command(string $signature, Closure $callback): ClosureCommand;

    /**
     * Add command classes before the console is built. The kernel keeps them for its lifetime.
     *
     * @param array<array-key, string> $commands
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function addCommands(array $commands): static;

    /**
     * Add command directories before the kernel scans them once at startup.
     *
     * @param array<array-key, string> $paths
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function addCommandPaths(array $paths): static;

    /**
     * Add console route files before the kernel loads them once at startup.
     *
     * @param array<array-key, string> $paths
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function addCommandRoutePaths(array $paths): static;

    /**
     * Register the given command with the console application.
     */
    public function registerCommand(SymfonyCommand $command): void;

    /**
     * Run an Artisan console command by name.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws CommandNotFoundException
     * @throws Throwable when application bootstrap or command execution fails
     */
    public function call(string $command, array $parameters = [], ?OutputInterface $outputBuffer = null): int;

    /**
     * Run an Artisan console command from an already-tokenized input.
     *
     * @throws CommandNotFoundException
     * @throws Throwable when application bootstrap or command execution fails
     */
    public function callInput(InputInterface $input, ?OutputInterface $outputBuffer = null): int;

    /**
     * Queue the given console command.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function queue(string $command, array $parameters = []): PendingDispatch;

    /**
     * Get the registered command instance with the given name, if any.
     */
    public function findCommand(string $name): ?SymfonyCommand;

    /**
     * Register a callback to be invoked when the command lifecycle duration exceeds a given amount of time.
     *
     * Duration handlers persist on the shared kernel for the worker lifetime
     * and run on every subsequent command.
     *
     * @param callable(CarbonImmutable, InputInterface, int): mixed $handler
     */
    #[BootOnly(whenShared: true)]
    public function whenCommandLifecycleIsLongerThan(CarbonInterval|DateTimeInterface|float|int $threshold, callable $handler): void;

    /**
     * Get the time the command being handled started.
     */
    public function commandStartedAt(): ?CarbonImmutable;

    /**
     * Get all of the commands registered with the console.
     *
     * @return array<string, SymfonyCommand>
     */
    public function all(): array;

    /**
     * Get the output for the last run command.
     */
    public function output(): string;

    /**
     * Set the Artisan application instance.
     */
    public function setArtisan(?Application $artisan): void;

    /**
     * Terminate the application.
     */
    public function terminate(InputInterface $input, int $status): void;

    /**
     * Get the Artisan application instance.
     */
    public function getArtisan(): Application;
}
