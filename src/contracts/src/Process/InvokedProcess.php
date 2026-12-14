<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Process;

use Hypervel\Process\Exceptions\ProcessTimedOutException;

interface InvokedProcess
{
    /**
     * Get the process ID if the process is still running.
     */
    public function id(): ?int;

    /**
     * Get the command line for the process.
     */
    public function command(): string;

    /**
     * Send a signal to the process.
     *
     * @return $this
     */
    public function signal(int $signal): static;

    /**
     * Determine if the process is still running.
     */
    public function running(): bool;

    /**
     * Get the standard output for the process.
     */
    public function output(): string;

    /**
     * Get the error output for the process.
     */
    public function errorOutput(): string;

    /**
     * Get the latest standard output for the process.
     */
    public function latestOutput(): string;

    /**
     * Get the latest error output for the process.
     */
    public function latestErrorOutput(): string;

    /**
     * Ensure that the process has not timed out.
     *
     * @throws ProcessTimedOutException
     */
    public function ensureNotTimedOut(): void;

    /**
     * Wait for the process to finish.
     *
     * @param null|(callable(string, string): mixed) $output
     *
     * @throws ProcessTimedOutException
     */
    public function wait(?callable $output = null): ProcessResult;

    /**
     * Wait until the given callback returns true.
     *
     * @param null|(callable(string, string): mixed) $output
     *
     * @throws ProcessTimedOutException
     */
    public function waitUntil(?callable $output = null): ProcessResult;

    /**
     * Stop the process if it is still running.
     */
    public function stop(float $timeout = 10, ?int $signal = null): ?int;
}
