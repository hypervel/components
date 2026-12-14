<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Testing;

use FilesystemIterator;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\PendingConnection;
use Hypervel\Testing\ParallelTesting;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

use function array_pop;
use function explode;
use function hash;
use function implode;
use function is_dir;
use function spl_object_id;

class FakeSftpFilesystem
{
    protected string $root;

    public function __construct()
    {
        $this->root = ParallelTesting::tempDir('SshFake-' . spl_object_id($this));
        $this->deleteDirectory($this->root);
        $this->createDirectory($this->root);
    }

    /**
     * Open a fake SFTP handle for an SSH target.
     */
    public function open(PendingConnection $connection, string $remoteTemporaryDirectory): FakeSftp
    {
        $targetRoot = $this->root . '/' . hash('xxh128', $connection->host() . '|' . $connection->getPort());
        $this->createDirectory($targetRoot);
        $sftp = new FakeSftp($this, $targetRoot);

        if (! $sftp->exists($remoteTemporaryDirectory)) {
            $sftp->makeDirectory($remoteTemporaryDirectory, recursive: true);
        }

        return $sftp;
    }

    /**
     * Resolve a remote path inside one target filesystem.
     */
    public function path(string $targetRoot, string $remotePath): string
    {
        $segments = [];

        foreach (explode('/', $remotePath) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($segments === []) {
                    throw new SftpException("Remote path [{$remotePath}] escapes the fake SSH filesystem.");
                }

                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return $segments === []
            ? $targetRoot
            : $targetRoot . '/' . implode('/', $segments);
    }

    /**
     * Remove owned fake filesystem state.
     */
    public function __destruct()
    {
        try {
            $this->deleteDirectory($this->root);
        } catch (Throwable) {
            // Destructors cannot safely throw during process shutdown.
        }
    }

    /**
     * Create a local fake filesystem directory.
     */
    protected function createDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
        try {
            $created = mkdir($path, 0700, true);
        } catch (Throwable $exception) {
            throw new SftpException("Unable to create fake SSH filesystem directory [{$path}].", previous: $exception);
        }

        if (! $created && ! is_dir($path)) {
            throw new SftpException("Unable to create fake SSH filesystem directory [{$path}].");
        }
    }

    /**
     * Delete a local fake filesystem directory tree.
     */
    protected function deleteDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            if (! $item instanceof SplFileInfo) {
                continue;
            }

            $this->removePath(
                $item->getPathname(),
                $item->isDir() && ! $item->isLink(),
            );
        }

        $this->removePath($path, true);
    }

    /**
     * Remove a local fake filesystem path.
     */
    protected function removePath(string $path, bool $directory): void
    {
        try {
            $removed = $directory ? rmdir($path) : unlink($path);
        } catch (Throwable $exception) {
            throw new SftpException("Unable to remove fake SSH filesystem path [{$path}].", previous: $exception);
        }

        if (! $removed) {
            throw new SftpException("Unable to remove fake SSH filesystem path [{$path}].");
        }
    }
}
