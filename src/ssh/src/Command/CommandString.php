<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Command;

use Hypervel\Support\ProcessUtils;
use InvalidArgumentException;
use SensitiveParameter;
use ValueError;

use function implode;
use function preg_match;
use function str_contains;

class CommandString
{
    public const SUDO_PROMPT = 'hypervel-sudo-password:';

    /**
     * Quote a remote shell argument without changing its bytes in the local locale.
     */
    public static function escapeArgument(#[SensitiveParameter] string $argument): string
    {
        if (str_contains($argument, "\0")) {
            throw new ValueError('A shell argument cannot contain a null byte.');
        }

        return ProcessUtils::escapeArgument($argument);
    }

    /**
     * Apply an inline environment prefix to a command.
     *
     * @param array<string, bool|float|int|string> $environment
     */
    public static function withEnvironment(string $command, array $environment): string
    {
        if ($environment === []) {
            return $command;
        }

        $variables = [];

        foreach ($environment as $name => $value) {
            static::validateEnvironmentName($name);
            $variables[] = $name . '=' . self::escapeArgument((string) $value);
        }

        return implode(' ', $variables) . ' ' . $command;
    }

    /**
     * Wrap a command with sudo.
     */
    public static function withSudo(string $command, #[SensitiveParameter] ?string $password = null, ?string $user = null): string
    {
        $parts = ['sudo'];

        if ($password === null) {
            $parts[] = '-n';
        } else {
            $parts[] = '-S';
            $parts[] = '-p';
            $parts[] = self::escapeArgument(self::SUDO_PROMPT);
        }

        if ($user !== null) {
            $parts[] = '-u';
            $parts[] = self::escapeArgument($user);
        }

        $parts[] = '--';
        $parts[] = 'sh';
        $parts[] = '-c';
        $parts[] = self::escapeArgument($command);

        return implode(' ', $parts);
    }

    /**
     * Add a sudo password to stdin.
     */
    public static function sudoInput(#[SensitiveParameter] ?string $password, #[SensitiveParameter] ?string $input, string $command, ?string $user): SudoInput|string|null
    {
        if ($password === null) {
            return $input;
        }

        return new SudoInput($password, $input, $command, $user);
    }

    /**
     * Validate an environment variable name.
     */
    public static function validateEnvironmentName(string $name): void
    {
        if (! preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $name)) {
            throw new InvalidArgumentException("Invalid SSH environment variable name [{$name}].");
        }
    }
}
