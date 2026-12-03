<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use ErrorException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\Sftp;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class DirectorySyncPlanner
{
    public function __construct(
        protected Sftp $sftp,
        protected int $bufferSize = 262144,
    ) {
    }

    /**
     * Build a directory sync plan from one local and remote view.
     */
    public function plan(string $localDirectory, string $remoteDirectory, bool $delete = false, bool $checksum = false): DirectorySyncPlan
    {
        if (! is_dir($localDirectory)) {
            throw new SftpException("Local directory [{$localDirectory}] does not exist.");
        }

        $localFiles = $this->localFiles($localDirectory);
        $filesToUpload = [];
        $skipped = [];

        $directory = new RemoteDirectory($this->sftp, $remoteDirectory);
        foreach ($localFiles as $relativePath => $file) {
            $relativePath = (string) $relativePath;
            $remotePath = $directory->file($relativePath);

            if ($this->remoteFileIsCurrent($file, $remotePath, $checksum)) {
                $skipped[] = $relativePath;

                continue;
            }

            $filesToUpload[$relativePath] = $file;
        }

        if (! $delete) {
            return new DirectorySyncPlan($filesToUpload, $skipped, [], []);
        }

        $files = [];
        $directories = [];
        if ($this->sftp->exists($remoteDirectory)) {
            $localDirectories = array_flip($this->localDirectories($localDirectory));

            foreach ($this->walk($remoteDirectory) as $relativePath => $isDirectory) {
                $remotePath = $this->joinRemotePath($remoteDirectory, $relativePath);
                if ($isDirectory && ! isset($localDirectories[$relativePath])) {
                    $directories[$relativePath] = $remotePath;
                } elseif (! $isDirectory && ! isset($localFiles[$relativePath])) {
                    $files[$relativePath] = $remotePath;
                }
            }

            ksort($files);
        }

        return new DirectorySyncPlan($filesToUpload, $skipped, $files, $directories);
    }

    /**
     * Delete remote entries captured by a plan.
     *
     * @return array<int, string>
     */
    public function deleteRemoteEntries(DirectorySyncPlan $plan): array
    {
        $deleted = [];

        foreach ($plan->filesToDelete() as $relativePath => $remotePath) {
            $this->sftp->delete($remotePath);
            $deleted[] = (string) $relativePath;
        }

        $directories = $plan->directoriesToDelete();

        foreach ($directories as $relativePath => $remotePath) {
            $this->sftp->removeDirectory($remotePath);
            $deleted[] = (string) $relativePath . '/';
        }

        return $deleted;
    }

    /**
     * Determine if the remote file already matches the local file.
     */
    protected function remoteFileIsCurrent(SplFileInfo $localFile, string $remotePath, bool $checksum): bool
    {
        $attributes = $this->sftp->entryAttributes($remotePath);
        if ($attributes === null) {
            return false;
        }
        if ($attributes->isLink()) {
            throw new SftpException("The remote transfer path [{$remotePath}] is a symbolic link.");
        }
        if (! $attributes->isFile()) {
            throw new SftpException("The remote transfer path [{$remotePath}] is not a regular file.");
        }
        $size = $attributes->size() ?? throw new SftpException("Remote path [{$remotePath}] did not include a size.");
        if ($size !== $localFile->getSize()) {
            return false;
        }

        if ($checksum) {
            return $this->localHash($localFile->getPathname()) === $this->remoteHash($remotePath);
        }

        // SFTP cannot preserve the source mtime, so a same-size remote file is
        // current when it is at least as new.
        $lastModified = $attributes->lastModified() ?? throw new SftpException("Remote path [{$remotePath}] did not include an mtime.");

        return $lastModified >= $localFile->getMTime();
    }

    /**
     * Get local files keyed by relative path.
     *
     * @return array<string, SplFileInfo>
     */
    protected function localFiles(string $localDirectory): array
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($localDirectory, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        $files = [];

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            $files[str_replace(DIRECTORY_SEPARATOR, '/', $iterator->getSubPathname())] = $file;
        }

        ksort($files);

        return $files;
    }

    /**
     * Get local directories keyed by relative path.
     *
     * @return array<int, string>
     */
    protected function localDirectories(string $localDirectory): array
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($localDirectory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        $directories = [];

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isDir()) {
                continue;
            }

            $directories[] = str_replace(DIRECTORY_SEPARATOR, '/', $iterator->getSubPathname());
        }

        sort($directories);

        return $directories;
    }

    /**
     * Walk the remote tree, yielding directories after their children for deletion.
     *
     * @return iterable<string, bool>
     */
    protected function walk(string $directory, string $prefix = ''): iterable
    {
        foreach ($this->sftp->entries($directory) as $name => $attributes) {
            $relativePath = $prefix . $name;
            if ($attributes->isDirectory()) {
                yield from $this->walk($this->joinRemotePath($directory, $name), $relativePath . '/');
            }

            yield $relativePath => $attributes->isDirectory();
        }
    }

    /**
     * Hash a local file.
     */
    protected function localHash(string $localPath): string
    {
        // Hypervel converts filesystem warnings before false can be returned; preserve the OS reason as the previous exception.
        try {
            $hash = hash_file('sha256', $localPath);
        } catch (ErrorException $exception) {
            throw new SftpException("Unable to hash local file [{$localPath}].", previous: $exception);
        }

        if ($hash === false) {
            throw new SftpException("Unable to hash local file [{$localPath}].");
        }

        return $hash;
    }

    /**
     * Hash a remote file.
     */
    protected function remoteHash(string $remotePath): string
    {
        $stream = $this->sftp->readStream($remotePath);
        $context = hash_init('sha256');

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, $this->bufferSize);

                if ($chunk === false) {
                    throw new SftpException("Unable to read remote file [{$remotePath}] for hashing.");
                }

                if ($chunk !== '') {
                    hash_update($context, $chunk);
                }
            }
        } finally {
            fclose($stream);
        }

        return hash_final($context);
    }

    /**
     * Join a remote directory and relative path.
     */
    protected function joinRemotePath(string $remoteDirectory, string $relativePath): string
    {
        return rtrim($remoteDirectory, '/') . '/' . ltrim($relativePath, '/');
    }
}
