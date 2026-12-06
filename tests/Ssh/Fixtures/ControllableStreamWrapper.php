<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Fixtures;

use function min;
use function str_contains;
use function strlen;
use function substr;

class ControllableStreamWrapper
{
    /**
     * @var array<string, string>
     */
    public static array $contents = [];

    /**
     * @var array<string, int>
     */
    public static array $readFailures = [];

    /**
     * @var array<string, int>
     */
    public static array $writeLimits = [];

    /**
     * @var array<int, string>
     */
    public static array $events = [];

    public mixed $context;

    protected string $path = '';

    protected int $offset = 0;

    /**
     * Open a controlled stream.
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->path = $path;

        if (str_contains($mode, 'w')) {
            static::$contents[$path] = '';
        }

        static::$events[] = "open:{$path}";

        return true;
    }

    /**
     * Read controlled stream contents.
     */
    public function stream_read(int $count): false|string
    {
        if (isset(static::$readFailures[$this->path])) {
            $failureOffset = static::$readFailures[$this->path];

            if ($this->offset >= $failureOffset) {
                static::$events[] = "read-failed:{$this->path}";

                return false;
            }

            $count = min($count, $failureOffset - $this->offset);
        }

        $contents = static::$contents[$this->path] ?? '';
        $chunk = substr($contents, $this->offset, $count);
        $this->offset += strlen($chunk);

        return $chunk;
    }

    /**
     * Write controlled stream contents.
     */
    public function stream_write(string $contents): int
    {
        $current = static::$contents[$this->path] ?? '';

        if (isset(static::$writeLimits[$this->path])) {
            $remaining = static::$writeLimits[$this->path] - strlen($current);

            if ($remaining <= 0) {
                static::$events[] = "write-failed:{$this->path}";

                return 0;
            }

            $contents = substr($contents, 0, $remaining);
        }

        static::$contents[$this->path] = $current . $contents;

        return strlen($contents);
    }

    /**
     * Flush a controlled stream.
     */
    public function stream_flush(): bool
    {
        static::$events[] = "flush:{$this->path}";

        return true;
    }

    /**
     * Close a controlled stream.
     */
    public function stream_close(): void
    {
        static::$events[] = "close:{$this->path}";
    }

    /**
     * Determine if the controlled stream reached EOF.
     */
    public function stream_eof(): bool
    {
        return $this->offset >= strlen(static::$contents[$this->path] ?? '');
    }

    /**
     * Reset all controlled stream state.
     */
    public static function reset(): void
    {
        static::$contents = [];
        static::$readFailures = [];
        static::$writeLimits = [];
        static::$events = [];
    }
}
