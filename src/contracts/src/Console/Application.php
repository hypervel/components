<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Console;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

interface Application
{
    /**
     * Get the Hypervel application instance.
     */
    public function getHypervel(): ApplicationContract;

    /**
     * Add a command to the application.
     */
    public function add(SymfonyCommand $command): ?SymfonyCommand;

    /**
     * Get a registered command by name or alias.
     *
     * @throws CommandNotFoundException
     */
    public function get(string $name): SymfonyCommand;

    /**
     * Determine if a command exists.
     */
    public function has(string $name): bool;

    /**
     * Get all of the commands registered with the application.
     *
     * @return array<string, SymfonyCommand>
     */
    public function all(?string $namespace = null): array;

    /**
     * Run the console application.
     */
    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int;

    /**
     * Run an Artisan console command by name.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws CommandNotFoundException
     * @throws Throwable when command execution fails
     */
    public function call(string|SymfonyCommand $command, array $parameters = [], ?OutputInterface $outputBuffer = null): int;

    /**
     * Run an Artisan console command from an already-tokenized input.
     *
     * @throws CommandNotFoundException
     * @throws Throwable when command execution fails
     */
    public function callInput(InputInterface $input, ?OutputInterface $outputBuffer = null): int;

    /**
     * Get the output for the last run command.
     */
    public function output(): string;

    /**
     * Add a command, resolving through the application.
     */
    public function resolve(SymfonyCommand|string $command): ?SymfonyCommand;

    /**
     * Resolve an array of commands through the application.
     *
     * @param array<string|SymfonyCommand>|string|SymfonyCommand ...$commands
     * @return $this
     */
    public function resolveCommands(array|SymfonyCommand|string ...$commands): static;

    /**
     * Set the container command loader for lazy resolution.
     *
     * @return $this
     */
    public function setContainerCommandLoader(): static;
}
