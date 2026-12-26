<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Command;

use Hypervel\Coroutine\Coroutine;
use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Exceptions\CommandException;
use Hypervel\Ssh\Session;
use Hypervel\Ssh\Sftp\Sftp;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

use function bin2hex;
use function hrtime;
use function random_bytes;
use function rtrim;

class ScriptBuilder
{
    protected SensitiveParameterValue $contents;

    protected string $shell = '/bin/bash';

    protected ?string $temporaryDirectory = null;

    /**
     * @var array<int, bool|float|int|string>
     */
    protected array $arguments = [];

    /**
     * @var array<string, bool|float|int|string>
     */
    protected array $environment = [];

    public function __construct(
        protected Session $session,
        #[SensitiveParameter]
        string $contents,
        protected string $remoteTemporaryDirectory,
    ) {
        $this->contents = new SensitiveParameterValue($contents);
    }

    /**
     * Set the shell used to execute the script.
     */
    public function shell(string $shell): static
    {
        $this->shell = $shell;

        return $this;
    }

    /**
     * Set script arguments.
     *
     * @param array<int, bool|float|int|string> $arguments
     */
    public function args(array $arguments): static
    {
        $this->arguments = $arguments;

        return $this;
    }

    /**
     * Set inline environment variables.
     *
     * @param array<string, bool|float|int|string> $environment
     */
    public function env(array $environment): static
    {
        $this->environment = $environment;

        return $this;
    }

    /**
     * Run the script from a temporary remote file.
     */
    public function asTemporaryFile(?string $directory = null): static
    {
        $this->temporaryDirectory = $directory ?? $this->remoteTemporaryDirectory;

        return $this;
    }

    /**
     * Run the script.
     */
    public function run(?callable $output = null, bool $capture = true): CommandResult
    {
        return $this->runWithEvents(function () use ($output, $capture) {
            if ($this->temporaryDirectory !== null) {
                return $this->runTemporaryFile($this->temporaryDirectory, $output, $capture);
            }

            return $this->session->run($this->command(), $output, $this->contents(), capture: $capture);
        });
    }

    /**
     * Build the remote stdin-mode command.
     */
    public function command(): string
    {
        if ($this->temporaryDirectory !== null) {
            return $this->temporaryCommand($this->temporaryPath($this->temporaryDirectory));
        }

        return (new CommandBuilder($this->session, $this->shell))
            ->env($this->environment)
            ->arg('-s')
            ->arg('--')
            ->args($this->arguments)
            ->toString();
    }

    /**
     * Run the script from a temporary remote file.
     */
    protected function runTemporaryFile(string $temporaryDirectory, ?callable $output, bool $capture): CommandResult
    {
        $remotePath = $this->temporaryPath($temporaryDirectory);
        return $this->session->sftp(function (Sftp $sftp) use ($remotePath, $output, $capture): CommandResult {
            $operationException = null;

            try {
                $sftp->put($remotePath, $this->contents(), 0700);

                return $this->session->run($this->temporaryCommand($remotePath), $output, capture: $capture);
            } catch (Throwable $exception) {
                $operationException = $exception;

                throw $exception;
            } finally {
                try {
                    if ($sftp->exists($remotePath)) {
                        $sftp->delete($remotePath);
                    }
                } catch (Throwable $exception) {
                    throw Coroutine::preferCancellation($operationException, $exception);
                }
            }
        });
    }

    /**
     * Run a script operation with guarded lifecycle events.
     *
     * @param callable(): CommandResult $operation
     */
    protected function runWithEvents(callable $operation): CommandResult
    {
        $startedAt = hrtime(true) / 1e9;

        try {
            $result = $operation();
        } catch (Throwable $exception) {
            try {
                throw $exception;
            } finally {
                $this->session->dispatchScriptFailed($exception, $startedAt);
            }
        }

        if ($result->failed()) {
            $this->session->dispatchScriptFailed(
                new CommandException("The SSH script failed with exit code [{$result->exitCode()}].", $result),
                $startedAt,
            );

            return $result;
        }

        $this->session->dispatchScriptExecuted($result, $startedAt);

        return $result;
    }

    /**
     * Build the temporary-file command.
     */
    protected function temporaryCommand(string $remotePath): string
    {
        return (new CommandBuilder($this->session, $this->shell))
            ->env($this->environment)
            ->arg($remotePath)
            ->args($this->arguments)
            ->toString();
    }

    /**
     * Build a temporary remote path.
     */
    protected function temporaryPath(string $temporaryDirectory): string
    {
        return rtrim($temporaryDirectory, '/') . '/hypervel-ssh-script-' . bin2hex(random_bytes(8)) . '.sh';
    }

    /**
     * Get the retained script contents.
     */
    protected function contents(): string
    {
        return (string) $this->contents->getValue();
    }

    /**
     * Redact retained script contents from debug output.
     */
    public function __debugInfo(): array
    {
        return [
            'session' => $this->session,
            'contents' => '[redacted]',
            'shell' => $this->shell,
            'temporaryDirectory' => $this->temporaryDirectory,
            'arguments' => $this->arguments,
            'environment' => $this->environment,
        ];
    }
}
