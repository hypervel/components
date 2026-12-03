<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Command;

use InvalidArgumentException;
use SensitiveParameter;

class CommandString
{
    public const SUDO_PROMPT = 'hypervel-sudo-password:';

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
            $variables[] = $name . '=' . escapeshellarg((string) $value);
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
            $parts[] = escapeshellarg(self::SUDO_PROMPT);
        }

        if ($user !== null) {
            $parts[] = '-u';
            $parts[] = escapeshellarg($user);
        }

        $parts[] = '--';
        $parts[] = 'sh';
        $parts[] = '-c';
        $parts[] = escapeshellarg($command);

        return implode(' ', $parts);
    }

    /**
     * Add a sudo password to stdin.
     */
    public static function sudoInput(#[SensitiveParameter] ?string $password, #[SensitiveParameter] ?string $input): ?string
    {
        if ($password === null) {
            return $input;
        }

        return $password . "\n" . ($input ?? '');
    }

    /**
     * Determine if sudo output indicates an authentication failure.
     */
    public static function containsSudoAuthenticationFailure(string $output): bool
    {
        if (str_contains($output, self::SUDO_PROMPT)) {
            return true;
        }

        return str_contains($output, 'incorrect password')
            || str_contains($output, 'Sorry, try again.');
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
