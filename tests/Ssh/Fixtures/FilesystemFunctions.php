<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ssh\Fixtures {
    use Closure;
    use Throwable;

    class FilesystemFunctions
    {
        /**
         * @var array<string, Throwable>
         */
        protected static array $failures = [];

        /**
         * Fail the next call to a transfer filesystem function.
         */
        public static function failNext(string $function, Throwable $exception): void
        {
            static::$failures[$function] = $exception;
        }

        /**
         * Call a transfer filesystem function.
         */
        public static function call(string $function, Closure $callback): mixed
        {
            if (isset(static::$failures[$function])) {
                $exception = static::$failures[$function];
                unset(static::$failures[$function]);

                throw $exception;
            }

            return $callback();
        }

        /**
         * Reset all configured failures.
         */
        public static function reset(): void
        {
            static::$failures = [];
        }
    }
}

namespace Hypervel\Ssh\Transfer {
    use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;

    /**
     * Call the native file-open function.
     */
    function fopen(string $filename, string $mode, bool $useIncludePath = false, mixed $context = null): mixed
    {
        return FilesystemFunctions::call(
            'fopen',
            fn () => $context === null
                ? \fopen($filename, $mode, $useIncludePath)
                : \fopen($filename, $mode, $useIncludePath, $context),
        );
    }

    /**
     * Call the native temporary-file function.
     */
    function tempnam(string $directory, string $prefix): string|false
    {
        return FilesystemFunctions::call(
            'tempnam',
            fn () => \tempnam($directory, $prefix),
        );
    }

    /**
     * Call the native permission function.
     */
    function chmod(string $filename, int $permissions): bool
    {
        return FilesystemFunctions::call(
            'chmod',
            fn () => \chmod($filename, $permissions),
        );
    }

    /**
     * Call the native rename function.
     */
    function rename(string $from, string $to, mixed $context = null): bool
    {
        return FilesystemFunctions::call(
            'rename',
            fn () => $context === null
                ? \rename($from, $to)
                : \rename($from, $to, $context),
        );
    }

    /**
     * Call the native file-hash function.
     *
     * @param array<string, mixed> $options
     */
    function hash_file(string $algorithm, string $filename, bool $binary = false, array $options = []): string|false
    {
        return FilesystemFunctions::call(
            'hash_file',
            fn () => \hash_file($algorithm, $filename, $binary, $options),
        );
    }
}

namespace Hypervel\Ssh\Rsync {
    use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;

    /**
     * Call the native temporary-file function.
     */
    function tempnam(string $directory, string $prefix): string|false
    {
        return FilesystemFunctions::call(
            'tempnam',
            fn () => \tempnam($directory, $prefix),
        );
    }

    /**
     * Call the native permission function.
     */
    function chmod(string $filename, int $permissions): bool
    {
        return FilesystemFunctions::call(
            'chmod',
            fn () => \chmod($filename, $permissions),
        );
    }

    /**
     * Call the native file-open function.
     */
    function fopen(string $filename, string $mode, bool $useIncludePath = false, mixed $context = null): mixed
    {
        return FilesystemFunctions::call(
            'fopen',
            fn () => $context === null
                ? \fopen($filename, $mode, $useIncludePath)
                : \fopen($filename, $mode, $useIncludePath, $context),
        );
    }

    /**
     * Call the native unlink function.
     */
    function unlink(string $filename, mixed $context = null): bool
    {
        return FilesystemFunctions::call(
            'unlink',
            fn () => $context === null
                ? \unlink($filename)
                : \unlink($filename, $context),
        );
    }
}

namespace Hypervel\Ssh {
    use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;

    /**
     * Close the native stream before simulating a teardown failure.
     */
    function fclose(mixed $stream): bool
    {
        $closed = \fclose($stream);

        return FilesystemFunctions::call('fclose', fn () => $closed);
    }

    /**
     * Call the native file-permissions function.
     */
    function fileperms(string $filename): int|false
    {
        return FilesystemFunctions::call(
            'fileperms',
            fn () => \fileperms($filename),
        );
    }
}

namespace Hypervel\Ssh\Testing {
    use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;

    /**
     * Call the native directory-removal function.
     */
    function rmdir(string $directory, mixed $context = null): bool
    {
        return FilesystemFunctions::call(
            'rmdir',
            fn () => $context === null
                ? \rmdir($directory)
                : \rmdir($directory, $context),
        );
    }

    /**
     * Call the native file-removal function.
     */
    function unlink(string $filename, mixed $context = null): bool
    {
        return FilesystemFunctions::call(
            'unlink',
            fn () => $context === null
                ? \unlink($filename)
                : \unlink($filename, $context),
        );
    }
}

namespace Hypervel\Ssh\Console\Concerns {
    use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;

    /**
     * Call the native file-read function.
     */
    function file_get_contents(
        string $filename,
        bool $useIncludePath = false,
        mixed $context = null,
        int $offset = 0,
        ?int $length = null,
    ): string|false {
        return FilesystemFunctions::call(
            'file_get_contents',
            fn () => match (true) {
                $length !== null => \file_get_contents($filename, $useIncludePath, $context, $offset, $length),
                $offset !== 0 => \file_get_contents($filename, $useIncludePath, $context, $offset),
                $context !== null => \file_get_contents($filename, $useIncludePath, $context),
                default => \file_get_contents($filename, $useIncludePath),
            },
        );
    }
}

namespace Hypervel\Ssh\Console {
    use Hypervel\Tests\Ssh\Fixtures\FilesystemFunctions;

    /**
     * Call the native file-open function.
     */
    function fopen(string $filename, string $mode, bool $useIncludePath = false, mixed $context = null): mixed
    {
        return FilesystemFunctions::call(
            'fopen',
            fn () => $context === null
                ? \fopen($filename, $mode, $useIncludePath)
                : \fopen($filename, $mode, $useIncludePath, $context),
        );
    }

    /**
     * Call the native directory-creation function.
     */
    function mkdir(string $directory, int $permissions = 0777, bool $recursive = false, mixed $context = null): bool
    {
        return FilesystemFunctions::call(
            'mkdir',
            fn () => $context === null
                ? \mkdir($directory, $permissions, $recursive)
                : \mkdir($directory, $permissions, $recursive, $context),
        );
    }

    /**
     * Call the native directory-scan function.
     *
     * @return array<int, string>|false
     */
    function scandir(string $directory, int $sortingOrder = SCANDIR_SORT_ASCENDING, mixed $context = null): array|false
    {
        return FilesystemFunctions::call(
            'scandir',
            fn () => $context === null
                ? \scandir($directory, $sortingOrder)
                : \scandir($directory, $sortingOrder, $context),
        );
    }
}
