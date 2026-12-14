<?php

declare(strict_types=1);

namespace Hypervel\Server\Entry;

use Psr\Log\LoggerInterface;
use Stringable;

class Logger implements LoggerInterface
{
    /**
     * Discard an emergency message.
     */
    public function emergency(string|Stringable $message, array $context = []): void
    {
    }

    /**
     * Discard an alert message.
     */
    public function alert(string|Stringable $message, array $context = []): void
    {
    }

    /**
     * Discard a critical message.
     */
    public function critical(string|Stringable $message, array $context = []): void
    {
    }

    /**
     * Discard an error message.
     */
    public function error(string|Stringable $message, array $context = []): void
    {
    }

    /**
     * Discard a warning message.
     */
    public function warning(string|Stringable $message, array $context = []): void
    {
    }

    /**
     * Discard a notice message.
     */
    public function notice(string|Stringable $message, array $context = []): void
    {
    }

    /**
     * Discard an info message.
     */
    public function info(string|Stringable $message, array $context = []): void
    {
    }

    /**
     * Discard a debug message.
     */
    public function debug(string|Stringable $message, array $context = []): void
    {
    }

    /**
     * Discard a message at the given level.
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
    }
}
