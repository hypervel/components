<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Testing\Concerns;

use Hypervel\Contracts\Console\Kernel as KernelContract;
use Hypervel\Testing\PendingCommand;

trait InteractsWithConsole
{
    /**
     * Indicates if the console output should be mocked.
     */
    public bool $mockConsoleOutput = true;

    /**
     * Indicates if the command is expected to output anything.
     */
    public ?bool $expectsOutput = null;

    /**
     * All of the expected output lines.
     *
     * @var array<int, string>
     */
    public array $expectedOutput = [];

    /**
     * All of the expected text to be present in the output.
     *
     * @var array<int, string>
     */
    public array $expectedOutputSubstrings = [];

    /**
     * All of the output lines that aren't expected to be displayed.
     *
     * @var array<array-key, bool>
     */
    public array $unexpectedOutput = [];

    /**
     * All of the text that is not expected to be present in the output.
     *
     * @var array<array-key, bool>
     */
    public array $unexpectedOutputSubstrings = [];

    /**
     * All of the expected questions.
     *
     * @var array<int, array{0: string, 1: mixed}>
     */
    public array $expectedQuestions = [];

    /**
     * All of the expected choice questions.
     *
     * @var array<string, array{expected: array<array-key, mixed>, strict: bool}>
     */
    public array $expectedChoices = [];

    /**
     * Invoke an Artisan command and return a mocked pending command or exit code.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function artisan(string $command, array $parameters = []): int|PendingCommand
    {
        return $this->mockConsoleOutput
            ? $this->mockArtisan($command, $parameters)
            : $this->realArtisan($command, $parameters);
    }

    /**
     * Invoke an Artisan command and return a mocked pending command.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function mockArtisan(string $command, array $parameters = []): PendingCommand
    {
        return new PendingCommand($this, $this->app, $command, $parameters);
    }

    /**
     * Invoke an Artisan command and return the exit code.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function realArtisan(string $command, array $parameters = []): int
    {
        return $this->app
            ->get(KernelContract::class)
            ->call($command, $parameters);
    }

    /**
     * Disable mocking the console output.
     *
     * Call this in setUp() before parent::setUp() if custom setup hooks invoke Artisan
     * commands and should not bind mocked console output.
     *
     * @return $this
     */
    protected function withoutMockingConsoleOutput(): static
    {
        $this->mockConsoleOutput = false;

        return $this;
    }
}
