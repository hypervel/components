<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Sftp;

use ErrorException;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Ssh\Exceptions\SftpException;
use SensitiveParameter;

use function clearstatcache;
use function closedir;
use function feof;
use function file_exists;
use function fwrite;
use function is_array;
use function is_resource;
use function is_string;
use function opendir;
use function readdir;
use function rtrim;
use function sort;
use function str_starts_with;
use function strlen;
use function substr;

class Sftp
{
    protected ?string $homeDirectory = null;

    public function __construct(
        protected mixed $resource,
    ) {
    }

    /**
     * Keep ownership of the live resources on this instance.
     */
    private function __clone(): void
    {
    }

    /**
     * Resolve a path relative to the SFTP login directory.
     */
    public function absolutePath(string $remotePath): string
    {
        if (str_starts_with($remotePath, '/')) {
            return $remotePath;
        }

        if ($this->homeDirectory === null) {
            $home = $this->callSftp('ssh2_sftp_realpath', $this->resource(), '.');
            if (! is_string($home) || $home === '') {
                throw new SftpException('Unable to resolve the remote home directory.');
            }

            $this->homeDirectory = rtrim($home, '/');
        }

        return $this->homeDirectory . '/' . $remotePath;
    }

    /**
     * Write contents to a remote file.
     */
    public function put(string $remotePath, #[SensitiveParameter] string $contents, ?int $mode = null): void
    {
        $stream = $this->writeStream($remotePath);
        $offset = 0;
        $length = strlen($contents);

        try {
            if ($mode !== null) {
                $this->chmod($remotePath, $mode & 0777);
            }

            while ($offset < $length) {
                $written = fwrite($stream, substr($contents, $offset));

                if ($written === false || $written === 0) {
                    throw new SftpException("Unable to write remote file [{$remotePath}].");
                }

                $offset += $written;
            }
        } finally {
            fclose($stream);
        }

        if ($mode !== null && ($mode & 07000) !== 0) {
            $this->chmod($remotePath, $mode);
        }
    }

    /**
     * Read contents from a remote file.
     */
    public function get(string $remotePath): string
    {
        $contents = $this->readContents($remotePath);

        if (! is_string($contents)) {
            throw new SftpException("Unable to read remote file [{$remotePath}].");
        }

        return $contents;
    }

    /**
     * Open a readable remote file stream.
     *
     * @return resource
     */
    public function readStream(string $remotePath): mixed
    {
        $wrapperPath = $this->wrapperPath($remotePath);
        ConnectionResolver::releaseIdleConnections();

        // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
        try {
            $stream = fopen($wrapperPath, 'rb');
        } catch (ErrorException $exception) {
            throw new SftpException("Unable to open remote file [{$remotePath}] for reading.", previous: $exception);
        }

        if (! is_resource($stream)) {
            throw new SftpException("Unable to open remote file [{$remotePath}] for reading.");
        }

        return $stream;
    }

    /**
     * Open a writable remote file stream.
     *
     * @return resource
     */
    public function writeStream(string $remotePath): mixed
    {
        $wrapperPath = $this->wrapperPath($remotePath);
        ConnectionResolver::releaseIdleConnections();

        try {
            $stream = fopen($wrapperPath, 'wb');
        } catch (ErrorException $exception) {
            throw new SftpException("Unable to open remote file [{$remotePath}] for writing.", previous: $exception);
        }

        if (! is_resource($stream)) {
            throw new SftpException("Unable to open remote file [{$remotePath}] for writing.");
        }

        return $stream;
    }

    /**
     * Determine if a remote path exists.
     */
    public function exists(string $remotePath): bool
    {
        $wrapperPath = $this->wrapperPath($remotePath);

        // Direct SFTP mutations and out-of-band remote changes bypass PHP's URL stat-cache invalidation.
        clearstatcache();
        ConnectionResolver::releaseIdleConnections();

        return file_exists($wrapperPath);
    }

    /**
     * Read the attributes of a directory entry without following a symbolic link.
     */
    public function entryAttributes(string $remotePath): ?FileAttributes
    {
        // A missing entry is expected when planning an upload.
        $attributes = @$this->callSftp('ssh2_sftp_lstat', $this->resource(), $remotePath);

        return is_array($attributes) ? new FileAttributes($attributes) : null;
    }

    /**
     * Delete a remote file.
     */
    public function delete(string $remotePath): void
    {
        if ($this->callSftp('ssh2_sftp_unlink', $this->resource(), $remotePath) !== true) {
            throw new SftpException("Unable to delete remote file [{$remotePath}].");
        }
    }

    /**
     * Create a remote directory.
     */
    public function makeDirectory(string $remotePath, int $mode = 0777, bool $recursive = false): void
    {
        if ($this->callSftp('ssh2_sftp_mkdir', $this->resource(), $remotePath, $mode, $recursive) !== true) {
            throw new SftpException("Unable to create remote directory [{$remotePath}].");
        }
    }

    /**
     * Remove a remote directory.
     */
    public function removeDirectory(string $remotePath): void
    {
        if ($this->callSftp('ssh2_sftp_rmdir', $this->resource(), $remotePath) !== true) {
            throw new SftpException("Unable to remove remote directory [{$remotePath}].");
        }
    }

    /**
     * Rename a remote path.
     */
    public function rename(string $from, string $to): void
    {
        if ($this->callSftp('ssh2_sftp_rename', $this->resource(), $from, $to) !== true) {
            throw new SftpException("Unable to rename remote path [{$from}] to [{$to}].");
        }
    }

    /**
     * Change a remote file mode.
     */
    public function chmod(string $remotePath, int $mode): void
    {
        if ($this->callSftp('ssh2_sftp_chmod', $this->resource(), $remotePath, $mode) !== true) {
            throw new SftpException("Unable to chmod remote path [{$remotePath}].");
        }
    }

    /**
     * Get remote file attributes.
     */
    public function attributes(string $remotePath): FileAttributes
    {
        return new FileAttributes($this->stat($remotePath));
    }

    /**
     * Get remote file size.
     */
    public function size(string $remotePath): int
    {
        return $this->attributes($remotePath)->size()
            ?? throw new SftpException("Remote path [{$remotePath}] did not include a size.");
    }

    /**
     * Get remote file modification time.
     */
    public function lastModified(string $remotePath): int
    {
        return $this->attributes($remotePath)->lastModified()
            ?? throw new SftpException("Remote path [{$remotePath}] did not include an mtime.");
    }

    /**
     * List remote files in a directory.
     *
     * @return array<int, string>
     */
    public function files(string $remotePath): array
    {
        return $this->listDirectory($remotePath, directories: false);
    }

    /**
     * List remote directories in a directory.
     *
     * @return array<int, string>
     */
    public function directories(string $remotePath): array
    {
        return $this->listDirectory($remotePath, directories: true);
    }

    /**
     * List directory entries with their attributes, without following symbolic links.
     *
     * @return iterable<string, FileAttributes>
     */
    public function entries(string $remotePath): iterable
    {
        $remotePath = $remotePath === '' ? '.' : $remotePath;

        foreach ($this->scanDirectory($remotePath) as $path) {
            if ($path === '.' || $path === '..') {
                continue;
            }

            $fullPath = rtrim($remotePath, '/') . '/' . $path;
            $attributes = $this->entryAttributes($fullPath);
            if ($attributes === null || $attributes->mode() === null || ($attributes->mode() & 0170000) === 0) {
                throw new SftpException("Unable to stat remote path [{$fullPath}].");
            }

            yield $path => $attributes;
        }
    }

    /**
     * Close the SFTP subsystem.
     */
    public function close(): void
    {
        $this->resource = null;
    }

    /**
     * Get the stream wrapper path for a remote path.
     */
    protected function wrapperPath(string $remotePath): string
    {
        return 'ssh2.sftp://' . (int) $this->resource() . $this->absolutePath($remotePath);
    }

    /**
     * Read remote file contents.
     */
    protected function readContents(string $remotePath): string|false
    {
        $wrapperPath = $this->wrapperPath($remotePath);
        ConnectionResolver::releaseIdleConnections();

        try {
            return file_get_contents($wrapperPath);
        } catch (ErrorException $exception) {
            throw new SftpException("Unable to read remote file [{$remotePath}].", previous: $exception);
        }
    }

    /**
     * Stat a remote path.
     *
     * @return array<int|string, mixed>
     */
    protected function stat(string $remotePath): array
    {
        $resource = $this->resource();

        try {
            $attributes = $this->callSftp('ssh2_sftp_stat', $resource, $remotePath);
        } catch (ErrorException $exception) {
            throw new SftpException("Unable to stat remote path [{$remotePath}].", previous: $exception);
        }

        if (! is_array($attributes)) {
            throw new SftpException("Unable to stat remote path [{$remotePath}].");
        }

        return $attributes;
    }

    /**
     * List paths from a remote directory.
     *
     * @return array<int, string>
     */
    protected function listDirectory(string $remotePath, bool $directories): array
    {
        $results = [];
        foreach ($this->entries($remotePath) as $path => $attributes) {
            if ($directories === $attributes->isDirectory()) {
                $results[] = $path;
            }
        }

        return $results;
    }

    /**
     * Scan a remote directory.
     *
     * @return array<int, string>
     */
    protected function scanDirectory(string $remotePath): array
    {
        $wrapperPath = $this->wrapperPath($remotePath);
        ConnectionResolver::releaseIdleConnections();

        try {
            $directory = opendir($wrapperPath);
        } catch (ErrorException $exception) {
            throw new SftpException("Unable to list remote directory [{$remotePath}].", previous: $exception);
        }

        if (! is_resource($directory)) {
            throw new SftpException("Unable to list remote directory [{$remotePath}].");
        }

        $paths = [];

        try {
            while (true) {
                $path = readdir($directory);

                if ($path !== false) {
                    $paths[] = $path;

                    continue;
                }

                if (! feof($directory)) {
                    throw new SftpException("Unable to list remote directory [{$remotePath}].");
                }

                break;
            }
        } finally {
            closedir($directory);
        }

        sort($paths, SORT_LOCALE_STRING);

        return $paths;
    }

    /**
     * Call an ssh2_sftp_* function dynamically.
     *
     * @param callable-string $function
     */
    protected function callSftp(string $function, mixed ...$parameters): mixed
    {
        ConnectionResolver::releaseIdleConnections();

        return $function(...$parameters);
    }

    /**
     * Get the live SFTP resource.
     */
    protected function resource(): mixed
    {
        return $this->resource
            ?? throw new SftpException('The SSH SFTP handle has been closed.');
    }

    /**
     * Prevent live SFTP handles from being serialized.
     */
    public function __serialize(): array
    {
        throw new SftpException('Live SSH SFTP handles cannot be serialized.');
    }
}
