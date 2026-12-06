<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Command;

use Hypervel\Ssh\CommandResult;
use Hypervel\Ssh\Session;
use InvalidArgumentException;
use SensitiveParameter;
use SensitiveParameterValue;

use function array_map;
use function implode;

class CommandBuilder
{
    /**
     * @var array<int, bool|float|int|string>
     */
    protected array $arguments = [];

    /**
     * @var array<string, bool|float|int|string>
     */
    protected array $environment = [];

    protected bool $sudo = false;

    protected ?SensitiveParameterValue $sudoPassword = null;

    protected ?string $sudoUser = null;

    protected bool $tty = false;

    public function __construct(
        protected Session $session,
        protected string $command,
    ) {
        if ($command === '') {
            throw new InvalidArgumentException('SSH command executables must not be empty.');
        }
    }

    /**
     * Add a shell-escaped argument.
     */
    public function arg(bool|float|int|string $argument): static
    {
        $this->arguments[] = $argument;

        return $this;
    }

    /**
     * Add multiple shell-escaped arguments.
     *
     * @param array<int, bool|float|int|string> $arguments
     */
    public function args(array $arguments): static
    {
        foreach ($arguments as $argument) {
            $this->arg($argument);
        }

        return $this;
    }

    /**
     * Set inline environment variables.
     *
     * @param array<string, bool|float|int|string> $environment
     */
    public function env(array $environment): static
    {
        foreach ($environment as $name => $value) {
            CommandString::validateEnvironmentName($name);
            $this->environment[$name] = $value;
        }

        return $this;
    }

    /**
     * Run the command through sudo.
     */
    public function sudo(#[SensitiveParameter] ?string $password = null, ?string $user = null, bool $tty = false): static
    {
        $this->sudo = true;
        $this->sudoPassword = $password === null ? null : new SensitiveParameterValue($password);
        $this->sudoUser = $user;
        $this->tty = $tty;

        return $this;
    }

    /**
     * Run the built command.
     */
    public function run(?callable $output = null, bool $capture = true): CommandResult
    {
        return $this->session->run(
            command: $this->commandString(),
            output: $output,
            env: $this->environment,
            sudo: $this->sudo,
            sudoPassword: $this->sudoPassword(),
            sudoUser: $this->sudoUser,
            tty: $this->tty,
            capture: $capture,
        );
    }

    /**
     * Convert the builder to an escaped shell command.
     */
    public function toString(): string
    {
        $command = CommandString::withEnvironment($this->commandString(), $this->environment);

        return $this->sudo
            ? CommandString::withSudo($command, $this->sudoPassword(), $this->sudoUser)
            : $command;
    }

    /**
     * Redact retained sudo credentials from debug output.
     */
    public function __debugInfo(): array
    {
        return [
            'session' => $this->session,
            'command' => $this->command,
            'arguments' => $this->arguments,
            'environment' => $this->environment,
            'sudo' => $this->sudo,
            'sudoPassword' => $this->sudoPassword === null ? null : '[redacted]',
            'sudoUser' => $this->sudoUser,
            'tty' => $this->tty,
        ];
    }

    /**
     * Convert the builder to its command string.
     */
    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * Build the inline environment prefix.
     */
    protected function commandString(): string
    {
        return implode(' ', [
            CommandString::escapeArgument($this->command),
            ...array_map(fn (bool|float|int|string $argument): string => CommandString::escapeArgument((string) $argument), $this->arguments),
        ]);
    }

    /**
     * Get the retained sudo password.
     */
    protected function sudoPassword(): ?string
    {
        return $this->sudoPassword === null
            ? null
            : (string) $this->sudoPassword->getValue();
    }
}
