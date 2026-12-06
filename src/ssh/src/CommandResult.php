<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

use Hypervel\Ssh\Exceptions\CommandException;

use function str_contains;

class CommandResult
{
    public function __construct(
        protected int $exitCode = 0,
        protected string $output = '',
        protected string $errorOutput = '',
        protected ?string $command = null,
    ) {
    }

    /**
     * Create a successful command result.
     */
    public static function success(string $output = '', string $errorOutput = '', ?string $command = null): static
    {
        return new static(0, $output, $errorOutput, $command);
    }

    /**
     * Create a failed command result.
     */
    public static function failure(int $exitCode = 1, string $output = '', string $errorOutput = '', ?string $command = null): static
    {
        return new static($exitCode, $output, $errorOutput, $command);
    }

    /**
     * Determine if the command succeeded.
     */
    public function successful(): bool
    {
        return $this->exitCode === 0;
    }

    /**
     * Determine if the command failed.
     */
    public function failed(): bool
    {
        return ! $this->successful();
    }

    /**
     * Get the original command, when known.
     */
    public function command(): ?string
    {
        return $this->command;
    }

    /**
     * Get the command exit code.
     */
    public function exitCode(): int
    {
        return $this->exitCode;
    }

    /**
     * Get the command stdout.
     */
    public function output(): string
    {
        return $this->output;
    }

    /**
     * Determine if stdout contains the given string.
     */
    public function seeInOutput(string $output): bool
    {
        return str_contains($this->output(), $output);
    }

    /**
     * Get the command stderr.
     */
    public function errorOutput(): string
    {
        return $this->errorOutput;
    }

    /**
     * Determine if stderr contains the given string.
     */
    public function seeInErrorOutput(string $output): bool
    {
        return str_contains($this->errorOutput(), $output);
    }

    /**
     * Throw an exception if the command failed.
     *
     * @throws \Hypervel\Ssh\Exceptions\CommandException
     */
    public function throw(?callable $callback = null): static
    {
        if ($this->successful()) {
            return $this;
        }

        $command = $this->command ?? '<unknown>';
        $exception = new CommandException(
            "The SSH command [{$command}] failed with exit code [{$this->exitCode}].",
            $this,
        );

        if ($callback !== null) {
            $callback($this, $exception);
        }

        throw $exception;
    }

    /**
     * Throw an exception if the command failed and the given condition is true.
     *
     * @throws \Hypervel\Ssh\Exceptions\CommandException
     */
    public function throwIf(bool $condition, ?callable $callback = null): static
    {
        if ($condition) {
            return $this->throw($callback);
        }

        return $this;
    }
}
