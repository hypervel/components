<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use SensitiveParameter;

/**
 * @method static array<int, string> allDirectories(array<int, string>|string $directory)
 * @method static array<int, \Symfony\Component\Finder\SplFileInfo> allFiles(array<int, string>|string $directory, bool $hidden = false)
 * @method static int|false append(string $path, string $data, bool $lock = false)
 * @method static string basename(string $path)
 * @method static ($mode is null ? false|string : bool) chmod(string $path, int|null $mode = null)
 * @method static bool cleanDirectory(string $directory)
 * @method static void clearStatCache(string $path)
 * @method static bool copy(string $path, string $target)
 * @method static bool copyDirectory(string $directory, string $destination, int|null $options = null)
 * @method static bool delete(array<int, string>|string $paths)
 * @method static bool deleteDirectories(string $directory)
 * @method static bool deleteDirectory(string $directory, bool $preserve = false)
 * @method static array<int, string> directories(array<int, string>|string $directory, array<int, int|string>|int|string $depth = 0)
 * @method static string dirname(string $path)
 * @method static void ensureDirectoryExists(string $path, int $mode = 0755, bool $recursive = true)
 * @method static bool exists(string $path)
 * @method static string extension(string $path)
 * @method static array<int, \Symfony\Component\Finder\SplFileInfo> files(array<int, string>|string $directory, bool $hidden = false, array<int, int|string>|int|string $depth = 0)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static string get(string $path, bool $lock = false)
 * @method static mixed getRequire(string $path, array<string, mixed> $data = [])
 * @method static false|array<int, string> glob(string $pattern, int $flags = 0)
 * @method static string|null guessExtension(string $path)
 * @method static string|false hash(string $path, string $algorithm = 'xxh128')
 * @method static bool hasMacro(string $name)
 * @method static bool hasSameHash(string $firstFile, string $secondFile)
 * @method static bool isDirectory(string $directory)
 * @method static bool isEmptyDirectory(string $directory, bool $ignoreDotFiles = false)
 * @method static bool isFile(string $file)
 * @method static bool isReadable(string $path)
 * @method static bool isWritable(string $path)
 * @method static mixed json(string $path, int $flags = 0, bool $lock = false)
 * @method static int|false lastModified(string $path)
 * @method static \Hypervel\Support\LazyCollection<int, string> lines(string $path)
 * @method static bool|null link(string $target, string $link)
 * @method static void macro(string $name, callable $macro)
 * @method static bool makeDirectory(string $path, int $mode = 0755, bool $recursive = false, bool $force = false)
 * @method static string|false mimeType(string $path)
 * @method static bool missing(string $path)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static bool move(string $path, string $target)
 * @method static bool moveDirectory(string $from, string $to, bool $overwrite = false)
 * @method static string name(string $path)
 * @method static int|false prepend(string $path, string $data)
 * @method static int|false put(string $path, resource|string $contents, bool $lock = false)
 * @method static void relativeLink(string $target, string $link)
 * @method static void replaceInFile(array<int, string>|string $search, array<int, string>|string $replace, string $path)
 * @method static void replaceUsing(string $path, (\Closure(string): void) $writer, int|null $mode = null)
 * @method static mixed requireOnce(string $path, array<string, mixed> $data = [])
 * @method static string sharedGet(string $path)
 * @method static int|false size(string $path)
 * @method static string|false type(string $path)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Filesystem\Filesystem|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Filesystem\Filesystem, bool>|TUnlessReturnType : \Hypervel\Filesystem\Filesystem|TUnlessReturnType) : \Hypervel\Filesystem\Filesystem|TUnlessReturnType) unless<TUnlessParameter, TUnlessReturnType = never>(null|\Closure(\Hypervel\Filesystem\Filesystem): TUnlessParameter|TUnlessParameter $value = null, null|callable(\Hypervel\Filesystem\Filesystem, TUnlessParameter): (null|TUnlessReturnType|void) $callback = null, null|callable(\Hypervel\Filesystem\Filesystem, TUnlessParameter): (null|TUnlessReturnType|void) $default = null)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Filesystem\Filesystem|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Filesystem\Filesystem, bool>|TWhenReturnType : \Hypervel\Filesystem\Filesystem|TWhenReturnType) : \Hypervel\Filesystem\Filesystem|TWhenReturnType) when<TWhenParameter, TWhenReturnType = never>(null|\Closure(\Hypervel\Filesystem\Filesystem): TWhenParameter|TWhenParameter $value = null, null|callable(\Hypervel\Filesystem\Filesystem, TWhenParameter): (null|TWhenReturnType|void) $callback = null, null|callable(\Hypervel\Filesystem\Filesystem, TWhenParameter): (null|TWhenReturnType|void) $default = null)
 *
 * @see \Hypervel\Filesystem\Filesystem
 */
class File extends Facade
{
    /**
     * Write the contents of a file, replacing it atomically if it already exists.
     */
    public static function replace(string $path, #[SensitiveParameter] string $content, ?int $mode = null): void
    {
        static::getFacadeRoot()->replace($path, $content, $mode);
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'files';
    }
}
