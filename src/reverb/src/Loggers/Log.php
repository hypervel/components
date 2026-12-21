<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Loggers;

use Hypervel\Reverb\Contracts\Logger;

/**
 * @method static void error(string $message)
 * @method static void line(int $lines = 1)
 */
class Log
{
    /**
     * The logger instance.
     */
    protected static ?Logger $logger = null;

    /**
     * Log an informational message.
     */
    public static function info(string $title, ?string $message = null): void
    {
        (static::$logger ??= app(Logger::class))->info($title, $message);
    }

    /**
     * Log a message sent to the server.
     */
    public static function message(string $message): void
    {
        (static::$logger ??= app(Logger::class))->message($message);
    }

    /**
     * Proxy method calls to the logger instance.
     *
     * @param array<array-key, mixed> $arguments
     */
    public static function __callStatic(string $method, array $arguments): mixed
    {
        static::$logger ??= app(Logger::class);

        return static::$logger->{$method}(...$arguments);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$logger = null;
    }
}
