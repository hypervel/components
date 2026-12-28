<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Concerns;

use Hypervel\Support\Attributes\BootOnly;

use function call_user_func;
use function debug_backtrace;
use function file_get_contents;
use function is_null;
use function preg_match;
use function realpath;
use function rtrim;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Resolve dump sources for consumers that provide $basePath and $compiledViewPath properties.
 */
trait ResolvesDumpSource
{
    use ResolvesSourceHref;

    /**
     * Files that require special trace handling and their levels.
     *
     * @var array<string, int>
     */
    protected static array $adjustableTraces = [
        'symfony/var-dumper/Resources/functions/dump.php' => 1,
        'collections/src/Traits/EnumeratesValues.php' => 4,
    ];

    /**
     * The source resolver.
     *
     * @var null|(callable(): (null|array{0: string, 1: string, 2: null|int}))|false
     */
    protected static $dumpSourceResolver;

    /**
     * Resolve the source of the dump call.
     *
     * @return null|array{0: string, 1: string, 2: null|int}
     */
    public function resolveDumpSource(): ?array
    {
        if (static::$dumpSourceResolver === false) {
            return null;
        }

        if (static::$dumpSourceResolver) {
            return call_user_func(static::$dumpSourceResolver);
        }

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20);

        $sourceKey = null;

        foreach ($trace as $traceKey => $traceFile) {
            if (! isset($traceFile['file'])) {
                continue;
            }

            foreach (self::$adjustableTraces as $name => $key) {
                if (str_ends_with($traceFile['file'], $name)) {
                    $sourceKey = $traceKey + $key;
                    break;
                }
            }

            if (! is_null($sourceKey)) {
                break;
            }
        }

        if (is_null($sourceKey)) {
            return null;
        }

        $file = $trace[$sourceKey]['file'] ?? null;
        $line = $trace[$sourceKey]['line'] ?? null;

        if (is_null($file) || is_null($line)) {
            return null;
        }

        if ($this->isCompiledViewFile($file)) {
            $file = $this->getOriginalFileForCompiledView($file);
            $line = null;
        }

        // External views keep their original path rather than the compiled filename.
        $relativeFile = $file;

        if (str_starts_with($file, $this->basePath . DIRECTORY_SEPARATOR)) {
            $relativeFile = substr($file, strlen($this->basePath) + 1);
        }

        return [$file, $relativeFile, $line];
    }

    /**
     * Determine if the given file is a view compiled.
     */
    protected function isCompiledViewFile(string $file): bool
    {
        if (! $this->compiledViewPath) {
            return false;
        }

        // The compiler can use an extension other than .php; the footer identifies the source.
        // Frames contain resolved paths, and the compiler may create a symlinked directory after boot.
        $directory = realpath($this->compiledViewPath) ?: $this->compiledViewPath;

        return str_starts_with($file, rtrim($directory, '/') . DIRECTORY_SEPARATOR);
    }

    /**
     * Get the original view compiled file by the given compiled file.
     */
    protected function getOriginalFileForCompiledView(string $file): string
    {
        $contents = @file_get_contents($file);

        if ($contents === false) {
            return $file;
        }

        // The compiler writes the footer last; a template can contain the same text.
        preg_match('/.*\/\*\*PATH\s(.*)\sENDPATH/s', $contents, $matches);

        if (isset($matches[1])) {
            $file = $matches[1];
        }

        return $file;
    }

    /**
     * Set the resolver that resolves the source of the dump call.
     *
     * The resolver persists in a static property for the worker lifetime and
     * runs on every dump source resolution across all coroutines.
     *
     * @param null|(callable(): (null|array{0: string, 1: string, 2: null|int})) $callable
     */
    #[BootOnly]
    public static function resolveDumpSourceUsing(?callable $callable): void
    {
        static::$dumpSourceResolver = $callable;
    }

    /**
     * Don't include the location / file of the dump in dumps.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every dump source resolution across all coroutines.
     */
    #[BootOnly]
    public static function dontIncludeSource(): void
    {
        static::$dumpSourceResolver = false;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$dumpSourceResolver = null;
    }
}
