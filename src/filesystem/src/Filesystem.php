<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Closure;
use ErrorException;
use FilesystemIterator;
use Hypervel\Contracts\Filesystem\FileNotFoundException;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Json;
use Hypervel\Support\LazyCollection;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use Phar;
use RuntimeException;
use SensitiveParameter;
use SplFileInfo as NativeSplFileInfo;
use SplFileObject;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Process\Process;
use Throwable;
use UnexpectedValueException;

use function basename;
use function class_exists;
use function clearstatcache;
use function copy;
use function dirname;
use function extract;
use function file_exists;
use function file_put_contents;
use function filemtime;
use function filesize;
use function filetype;
use function finfo_file;
use function finfo_open;
use function func_get_args;
use function function_exists;
use function hash_equals;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_readable;
use function is_writable;
use function iterator_to_array;
use function json_decode;
use function pathinfo;
use function realpath;
use function rtrim;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function strncasecmp;
use function substr;
use function symlink;
use function umask;

class Filesystem
{
    use Conditionable;
    use Macroable;

    /**
     * Determine if a file or directory exists.
     *
     * @phpstan-impure
     */
    public function exists(string $path): bool
    {
        if ($this->hasDangerousStreamWrapper($path)) {
            return false;
        }

        return file_exists($path);
    }

    /**
     * Determine if a file or directory is missing.
     */
    public function missing(string $path): bool
    {
        return ! $this->exists($path);
    }

    /**
     * Get the contents of a file.
     *
     * @throws FileNotFoundException
     */
    public function get(string $path, bool $lock = false): string
    {
        if ($this->isFile($path)) {
            $contents = $lock ? $this->sharedGet($path) : @file_get_contents($path);

            if ($contents === false) {
                throw new FileNotFoundException("Unable to read file at path {$path}.");
            }

            return $contents;
        }

        throw new FileNotFoundException("File does not exist at path {$path}.");
    }

    /**
     * Get the contents of a file as decoded JSON.
     *
     * @throws FileNotFoundException
     */
    public function json(string $path, int $flags = 0, bool $lock = false): mixed
    {
        return json_decode($this->get($path, $lock), true, Json::MAXIMUM_NESTING_DEPTH + 1, $flags);
    }

    /**
     * Get contents of a file with shared access.
     */
    public function sharedGet(string $path): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new FileNotFoundException("Unable to read file at path {$path}.");
        }

        $contents = '';
        $exception = null;
        $locked = false;

        try {
            if (! @flock($handle, LOCK_SH)) {
                throw new RuntimeException("Unable to acquire a shared lock for file at path [{$path}].");
            }

            $locked = true;
            clearstatcache(true, $path);
            $read = @stream_get_contents($handle);

            if ($read === false) {
                throw new FileNotFoundException("Unable to read file at path {$path}.");
            }

            $contents = $read;
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        if ($locked) {
            try {
                if (! @flock($handle, LOCK_UN)) {
                    throw new RuntimeException("Unable to release the shared lock for file at path [{$path}].");
                }
            } catch (Throwable $throwable) {
                $exception = Coroutine::preferCancellation($exception, $throwable);
            }
        }

        try {
            if (! @fclose($handle)) {
                throw new RuntimeException("Unable to close file at path [{$path}].");
            }
        } catch (Throwable $throwable) {
            $exception = Coroutine::preferCancellation($exception, $throwable);
        }

        if ($exception !== null) {
            throw $exception;
        }

        return $contents;
    }

    /**
     * Get the returned value of a file.
     *
     * @param array<string, mixed> $data
     *
     * @throws FileNotFoundException
     */
    public function getRequire(string $path, array $data = []): mixed
    {
        if ($this->isFile($path)) {
            $__path = $path;
            $__data = $data;

            return (static function () use ($__path, $__data) {
                extract($__data, EXTR_SKIP);

                return require $__path;
            })();
        }

        throw new FileNotFoundException("File does not exist at path {$path}.");
    }

    /**
     * Require the given file once.
     *
     * @param array<string, mixed> $data
     *
     * @throws FileNotFoundException
     */
    public function requireOnce(string $path, array $data = []): mixed
    {
        if ($this->isFile($path)) {
            $__path = $path;
            $__data = $data;

            return (static function () use ($__path, $__data) {
                extract($__data, EXTR_SKIP);

                return require_once $__path;
            })();
        }

        throw new FileNotFoundException("File does not exist at path {$path}.");
    }

    /**
     * Get the contents of a file one line at a time.
     *
     * @return LazyCollection<int, string>
     *
     * @throws FileNotFoundException
     */
    public function lines(string $path): LazyCollection
    {
        if (! $this->isFile($path)) {
            throw new FileNotFoundException(
                "File does not exist at path {$path}."
            );
        }

        return new LazyCollection(function () use ($path) {
            $file = new SplFileObject($path);

            $file->setFlags(SplFileObject::DROP_NEW_LINE);

            while (! $file->eof()) {
                yield $file->fgets();
            }
        });
    }

    /**
     * Get the hash of the file at the given path.
     *
     * Defaults to xxh128 for fast app-internal file hashing. Pass a specific
     * algorithm explicitly when an external protocol requires one.
     */
    public function hash(string $path, string $algorithm = 'xxh128'): string|false
    {
        return @hash_file($algorithm, $path);
    }

    /**
     * Write the contents of a file.
     *
     * @param resource|string $contents
     */
    public function put(string $path, $contents, bool $lock = false): int|false
    {
        return file_put_contents($path, $contents, $lock ? LOCK_EX : 0);
    }

    /**
     * Write the contents of a file, replacing it atomically if it already exists.
     */
    public function replace(string $path, #[SensitiveParameter] string $content, ?int $mode = null): void
    {
        $this->replaceUsing($path, static function (string $tempPath) use ($content, $path): void {
            if (@file_put_contents($tempPath, $content) !== strlen($content)) {
                throw new RuntimeException("Unable to write the complete replacement contents for [{$path}].");
            }
        }, $mode);
    }

    /**
     * Give the writer a temporary path and publish the file only if it returns successfully.
     *
     * @param Closure(string): void $writer
     */
    public function replaceUsing(string $path, Closure $writer, ?int $mode = null): void
    {
        // If the path already exists and is a symlink, get the real path...
        clearstatcache(true, $path);

        $path = realpath($path) ?: $path;

        $directory = dirname($path);
        $tempPath = @tempnam($directory, basename($path));

        if ($tempPath === false) {
            throw new RuntimeException("Unable to create a temporary file for replacing [{$path}].");
        }

        try {
            // tempnam() can fall back to another filesystem, where rename() copies over the original.
            $temporaryDirectory = dirname($tempPath);
            if ($temporaryDirectory !== $directory && $temporaryDirectory !== realpath($directory)) {
                throw new RuntimeException("Unable to create a temporary file in [{$directory}].");
            }

            $writer($tempPath);

            if ($mode === null) {
                // A replacement may narrow permissions under the current umask, but must not widen them.
                clearstatcache();
                $mode = 0666 & ~umask();

                if (is_file($path)) {
                    $mode &= fileperms($path);
                }
            }

            // Apply permissions after writing so incomplete contents stay private and a restrictive
            // mode cannot block the write. Some filesystems, such as SMB mounts, do not support chmod.
            @chmod($tempPath, $mode);

            if (! @rename($tempPath, $path)) {
                throw new RuntimeException("Unable to replace [{$path}] with temporary file [{$tempPath}].");
            }
        } catch (Throwable $exception) {
            @unlink($tempPath);

            throw $exception;
        }
    }

    /**
     * Replace a given string within a given file.
     *
     * @param array<int, string>|string $search
     * @param array<int, string>|string $replace
     */
    public function replaceInFile(array|string $search, array|string $replace, string $path): void
    {
        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Unable to read file at path [{$path}].");
        }

        $contents = str_replace($search, $replace, $contents);

        if (@file_put_contents($path, $contents) !== strlen($contents)) {
            throw new RuntimeException("Unable to write the complete contents of file at path [{$path}].");
        }
    }

    /**
     * Prepend to a file.
     */
    public function prepend(string $path, string $data): int|false
    {
        if ($this->exists($path)) {
            return $this->put($path, $data . $this->get($path));
        }

        return $this->put($path, $data);
    }

    /**
     * Append to a file.
     */
    public function append(string $path, string $data, bool $lock = false): int|false
    {
        return file_put_contents($path, $data, FILE_APPEND | ($lock ? LOCK_EX : 0));
    }

    /**
     * Get or set UNIX mode of a file or directory.
     *
     * @return ($mode is null ? false|string : bool)
     */
    public function chmod(string $path, ?int $mode = null): string|bool
    {
        if ($mode !== null) {
            return chmod($path, $mode);
        }

        $permissions = @fileperms($path);

        return $permissions === false ? false : substr(sprintf('%o', $permissions), -4);
    }

    /**
     * Delete the file at a given path.
     *
     * @param array<int, string>|string $paths
     * @phpstan-impure
     */
    public function delete(array|string $paths): bool
    {
        $paths = is_array($paths) ? $paths : func_get_args();

        $success = true;

        foreach ($paths as $path) {
            try {
                if (! @unlink($path)) {
                    $success = false;
                }
            } catch (ErrorException) {
                $success = false;
            } finally {
                clearstatcache(false, $path);
            }
        }

        return $success;
    }

    /**
     * Move a file to a new location.
     */
    public function move(string $path, string $target): bool
    {
        return rename($path, $target);
    }

    /**
     * Copy a file to a new location.
     */
    public function copy(string $path, string $target): bool
    {
        return copy($path, $target);
    }

    /**
     * Create a symlink to the target file or directory.
     */
    public function link(string $target, string $link): ?bool
    {
        if (function_exists('symlink')) {
            return symlink($target, $link);
        }

        // ln would otherwise create the link inside an existing directory.
        if (is_dir($link)) {
            return false;
        }

        // Swoole can lose a successful command's exit code from PHP's shell functions once it has waited on another process.
        return (new Process(['ln', '-sn', '--', $target, $link], timeout: null))->run() === 0;
    }

    /**
     * Create a relative symlink to the target file or directory.
     *
     * @throws RuntimeException
     */
    public function relativeLink(string $target, string $link): void
    {
        if (! class_exists(SymfonyFilesystem::class)) {
            throw new RuntimeException(
                'To enable support for relative links, please install the symfony/filesystem package.'
            );
        }

        $relativeTarget = (new SymfonyFilesystem)->makePathRelative($target, dirname($link));

        if ($this->link($this->isFile($target) ? rtrim($relativeTarget, '/') : $relativeTarget, $link) === false) {
            throw new RuntimeException("Unable to create a relative link from [{$link}] to [{$target}].");
        }
    }

    /**
     * Extract the file name from a file path.
     */
    public function name(string $path): string
    {
        return pathinfo($path, PATHINFO_FILENAME);
    }

    /**
     * Extract the trailing name component from a file path.
     */
    public function basename(string $path): string
    {
        return pathinfo($path, PATHINFO_BASENAME);
    }

    /**
     * Extract the parent directory from a file path.
     */
    public function dirname(string $path): string
    {
        return pathinfo($path, PATHINFO_DIRNAME);
    }

    /**
     * Extract the file extension from a file path.
     */
    public function extension(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION);
    }

    /**
     * Guess the file extension from the MIME type of a given file.
     *
     * @throws RuntimeException
     */
    public function guessExtension(string $path): ?string
    {
        if (! class_exists(MimeTypes::class)) {
            throw new RuntimeException(
                'To enable support for guessing extensions, please install the symfony/mime package.'
            );
        }

        $mimeType = $this->mimeType($path);

        return $mimeType === false ? null : (new MimeTypes)->getExtensions($mimeType)[0] ?? null;
    }

    /**
     * Get the file type of a given file.
     */
    public function type(string $path): string|false
    {
        return @filetype($path);
    }

    /**
     * Get the MIME type of a given file.
     */
    public function mimeType(string $path): string|false
    {
        $fileInfo = @finfo_open(FILEINFO_MIME_TYPE);

        return $fileInfo === false ? false : @finfo_file($fileInfo, $path);
    }

    /**
     * Get the file size of a given file.
     */
    public function size(string $path): int|false
    {
        return @filesize($path);
    }

    /**
     * Get the file's last modification time.
     */
    public function lastModified(string $path): int|false
    {
        return @filemtime($path);
    }

    /**
     * Determine if the given path is a directory.
     *
     * @phpstan-impure
     */
    public function isDirectory(string $directory): bool
    {
        return is_dir($directory);
    }

    /**
     * Determine if the given path is a directory that does not contain any other files or directories.
     */
    public function isEmptyDirectory(string $directory, bool $ignoreDotFiles = false): bool
    {
        return ! Finder::create()->ignoreDotFiles($ignoreDotFiles)->in($directory)->depth(0)->hasResults();
    }

    /**
     * Determine if the given path is readable.
     */
    public function isReadable(string $path): bool
    {
        return is_readable($path);
    }

    /**
     * Determine if the given path is writable.
     */
    public function isWritable(string $path): bool
    {
        return is_writable($path);
    }

    /**
     * Determine if two files are the same by comparing their hashes.
     */
    public function hasSameHash(string $firstFile, string $secondFile): bool
    {
        $hash = @hash_file('xxh128', $firstFile);

        return $hash && hash_equals($hash, (string) @hash_file('xxh128', $secondFile));
    }

    /**
     * Determine if the given path is a file.
     */
    public function isFile(string $file): bool
    {
        if ($this->hasDangerousStreamWrapper($file)) {
            return false;
        }

        return is_file($file);
    }

    /**
     * Determine if the given path reads from a phar archive other than the running one.
     *
     * The require helpers use isFile(), so this also prevents them from executing scripts from uploaded archives.
     */
    protected function hasDangerousStreamWrapper(string $path): bool
    {
        // Avoid lowercasing entire paths on these frequently called checks.
        if (strncasecmp($path, 'phar://', 7) !== 0) {
            return false;
        }

        $running = class_exists(Phar::class, false) ? Phar::running() : '';

        // On POSIX, normalizing backslashes could allow a separate archive named app.phar\other.phar.
        return $running === '' || ! str_starts_with($path, $running . '/');
    }

    /**
     * Find path names matching a given pattern.
     *
     * @return list<string>
     * @throws RuntimeException
     */
    public function glob(string $pattern, int $flags = 0): array
    {
        return glob_paths($pattern, $flags);
    }

    /**
     * Get an array of all files in a directory.
     *
     * @param array<int, string>|string $directory
     * @param array<int, int|string>|int|string $depth
     * @return list<SplFileInfo>
     */
    public function files(array|string $directory, bool $hidden = false, array|string|int $depth = 0): array
    {
        $files = iterator_to_array(
            Finder::create()->files()->ignoreDotFiles(! $hidden)->in($directory)->depth($depth)->sortByName(),
            false
        );

        // Isolate getContents() warnings without keeping two sets of file objects in memory.
        for ($index = 0; isset($files[$index]); ++$index) {
            $file = $files[$index];
            $files[$index] = new FileInfo($file->getPathname(), $file->getRelativePath(), $file->getRelativePathname());
        }

        return $files;
    }

    /**
     * Get all of the files from the given directory (recursive).
     *
     * @param array<int, string>|string $directory
     * @return list<SplFileInfo>
     */
    public function allFiles(array|string $directory, bool $hidden = false): array
    {
        return $this->files($directory, $hidden, []);
    }

    /**
     * Get all of the directories within a given directory.
     *
     * @param array<int, string>|string $directory
     * @param array<int, int|string>|int|string $depth
     * @return list<string>
     */
    public function directories(array|string $directory, array|string|int $depth = 0): array
    {
        $directories = [];

        foreach (Finder::create()->in($directory)->directories()->depth($depth)->sortByName() as $dir) {
            $directories[] = $dir->getPathname();
        }

        return $directories;
    }

    /**
     * Get all the directories within a given directory (recursive).
     *
     * @param array<int, string>|string $directory
     * @return list<string>
     */
    public function allDirectories(array|string $directory): array
    {
        return $this->directories($directory, []);
    }

    /**
     * Ensure a directory exists.
     */
    public function ensureDirectoryExists(string $path, int $mode = 0755, bool $recursive = true): void
    {
        if ($this->isDirectory($path)) {
            return;
        }

        if (! $this->makeDirectory($path, $mode, $recursive, true) && ! $this->isDirectory($path)) {
            throw new RuntimeException("Unable to create directory [{$path}].");
        }
    }

    /**
     * Create a directory.
     */
    public function makeDirectory(string $path, int $mode = 0755, bool $recursive = false, bool $force = false): bool
    {
        if ($force) {
            return @mkdir($path, $mode, $recursive);
        }

        return mkdir($path, $mode, $recursive);
    }

    /**
     * Move a directory.
     */
    public function moveDirectory(string $from, string $to, bool $overwrite = false): bool
    {
        if ($overwrite && $this->isDirectory($to) && ! $this->deleteDirectory($to)) {
            return false;
        }

        return @rename($from, $to) === true;
    }

    /**
     * Copy a directory from one location to another.
     */
    public function copyDirectory(string $directory, string $destination, ?int $options = null): bool
    {
        if (! $this->isDirectory($directory)) {
            return false;
        }

        $options = $options ?: FilesystemIterator::SKIP_DOTS;

        // If the destination directory does not actually exist, we will go ahead and
        // create it recursively, which just gets the destination prepared to copy
        // the files over. Once we make the directory we'll proceed the copying.
        $this->ensureDirectoryExists($destination, 0777);

        $items = new FilesystemIterator($directory, $options);

        /** @var NativeSplFileInfo $item */
        foreach ($items as $item) {
            // As we spin through items, we will check to see if the current file is actually
            // a directory or a file. When it is actually a directory we will need to call
            // back into this function recursively to keep copying these nested folders.
            $target = $destination . '/' . $item->getBasename();

            if ($item->isDir()) {
                $path = $item->getPathname();

                if (! $this->copyDirectory($path, $target, $options)) {
                    return false;
                }
            }

            // If the current items is just a regular file, we will just copy this to the new
            // location and keep looping. If for some reason the copy fails we'll bail out
            // and return false, so the developer is aware that the copy process failed.
            elseif (! $this->copy($item->getPathname(), $target)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Recursively delete a directory.
     *
     * The directory itself may be optionally preserved.
     */
    public function deleteDirectory(string $directory, bool $preserve = false): bool
    {
        // Removing a linked directory must never recurse into its unowned target.
        if (! $preserve && is_link($directory)) {
            return $this->delete($directory);
        }

        if (! $this->isDirectory($directory)) {
            return false;
        }

        try {
            $items = new FilesystemIterator($directory);
        } catch (UnexpectedValueException $exception) {
            // Another process may remove the directory after the check above.
            $this->clearStatCache($directory);

            if (! $this->isDirectory($directory)) {
                return false;
            }

            throw $exception;
        }

        $success = true;

        /** @var NativeSplFileInfo $item */
        foreach ($items as $item) {
            // If the item is a directory, we can just recurse into the function and
            // delete that sub-directory otherwise we'll just delete the file and
            // keep iterating through each file until the directory is cleaned.
            if ($item->isDir() && ! $item->isLink()) {
                if (! $this->deleteDirectory($item->getPathname())) {
                    $success = false;
                }
            }

            // If the item is just a file, we can go ahead and delete it since we're
            // just looping through and waxing all of the files in this directory
            // and calling directories recursively, so we delete the real path.
            else {
                if (! $this->delete($item->getPathname())) {
                    $success = false;
                }
            }
        }

        unset($items);

        if (! $preserve && ! @rmdir($directory)) {
            $success = false;
        }

        return $success;
    }

    /**
     * Remove all of the directories within a given directory.
     */
    public function deleteDirectories(string $directory): bool
    {
        $allDirectories = $this->directories($directory);

        if (! empty($allDirectories)) {
            $success = true;

            foreach ($allDirectories as $directoryName) {
                if (! $this->deleteDirectory($directoryName)) {
                    $success = false;
                }
            }

            return $success;
        }

        return false;
    }

    /**
     * Empty the specified directory of all files and folders.
     */
    public function cleanDirectory(string $directory): bool
    {
        return $this->deleteDirectory($directory, true);
    }

    /**
     * Clear file status cache.
     */
    public function clearStatCache(string $path): void
    {
        clearstatcache(true, $path);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
