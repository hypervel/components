<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Command;

use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Session;
use SensitiveParameter;
use SensitiveParameterValue;

class SudoBuilder
{
    protected ?SensitiveParameterValue $password;

    public function __construct(
        protected Session $session,
        #[SensitiveParameter]
        ?string $password = null,
        protected ?string $user = null,
        protected bool $tty = false,
    ) {
        $this->password = $password === null ? null : new SensitiveParameterValue($password);
    }

    /**
     * Run a command through sudo.
     *
     * @param array<string, bool|float|int|string> $env
     */
    public function run(
        string $command,
        ?callable $output = null,
        #[SensitiveParameter]
        ?string $input = null,
        array $env = [],
        bool $capture = true,
    ): CommandResult {
        return $this->session->run(
            command: $command,
            output: $output,
            input: $input,
            env: $env,
            sudo: true,
            sudoPassword: $this->password(),
            sudoUser: $this->user,
            tty: $this->tty,
            capture: $capture,
        );
    }

    /**
     * Upload a local file through sudo install.
     */
    public function upload(string $localPath, string $remotePath, ?int $mode = null, ?string $owner = null): int
    {
        return $this->session->upload(
            localPath: $localPath,
            remotePath: $remotePath,
            sudo: true,
            mode: $mode,
            owner: $owner,
            sudoPassword: $this->password(),
            sudoUser: $this->user,
        );
    }

    /**
     * Redact retained sudo credentials from debug output.
     */
    public function __debugInfo(): array
    {
        return [
            'session' => $this->session,
            'password' => $this->password === null ? null : '[redacted]',
            'user' => $this->user,
            'tty' => $this->tty,
        ];
    }

    /**
     * Get the retained sudo password.
     */
    protected function password(): ?string
    {
        return $this->password === null
            ? null
            : (string) $this->password->getValue();
    }
}
