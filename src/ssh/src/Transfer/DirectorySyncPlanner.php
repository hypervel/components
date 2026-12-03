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

        foreach ($localFiles as $relativePath => $file) {
            $remotePath = $this->joinRemotePath($remoteDirectory, $relativePath);

            if ($this->remoteFileIsCurrent($file, $remotePath, $checksum)) {
                $skipped[] = $relativePath;

                continue;
            }

            $filesToUpload[$relativePath] = $file;
        }

        if (! $delete) {
            return new DirectorySyncPlan($filesToUpload, $skipped, [], []);
        }

        return new DirectorySyncPlan(
            $filesToUpload,
            $skipped,
            $this->extraneousRemoteFiles($remoteDirectory, array_keys($localFiles)),
            $this->extraneousRemoteDirectories($localDirectory, $remoteDirectory),
        );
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
            $deleted[] = $relativePath;
        }

        $directories = $plan->directoriesToDelete();
        uksort($directories, fn (string $left, string $right): int => substr_count($right, '/') <=> substr_count($left, '/'));

        foreach ($directories as $relativePath => $remotePath) {
            $this->sftp->removeDirectory($remotePath);
            $deleted[] = rtrim($relativePath, '/') . '/';
        }

        return $deleted;
    }

    /**
     * Determine if the remote file already matches the local file.
     */
    protected function remoteFileIsCurrent(SplFileInfo $localFile, string $remotePath, bool $checksum): bool
    {
        if (! $this->sftp->exists($remotePath)) {
            return false;
        }

        if ($this->sftp->size($remotePath) !== $localFile->getSize()) {
            return false;
        }

        if ($checksum) {
            return $this->localHash($localFile->getPathname()) === $this->remoteHash($remotePath);
        }

        // SFTP cannot preserve the source mtime, so a same-size remote file is
        // current when it is at least as new.
        return $this->sftp->lastModified($remotePath) >= $localFile->getMTime();
    }

    /**
     * Get remote files that are absent locally.
     *
     * @param array<int, string> $localRelativePaths
     * @return array<string, string>
     */
    protected function extraneousRemoteFiles(string $remoteDirectory, array $localRelativePaths): array
    {
        $localSet = array_flip($localRelativePaths);
        $files = [];

        foreach ($this->remoteFiles($remoteDirectory) as $relativePath => $remotePath) {
            if (! isset($localSet[$relativePath])) {
                $files[$relativePath] = $remotePath;
            }
        }

        return $files;
    }

    /**
     * Get remote directories that are absent locally.
     *
     * @return array<string, string>
     */
    protected function extraneousRemoteDirectories(string $localDirectory, string $remoteDirectory): array
    {
        $localSet = array_flip($this->localDirectories($localDirectory));
        $directories = [];

        foreach ($this->remoteDirectories($remoteDirectory) as $relativePath => $remotePath) {
            if (! isset($localSet[$relativePath])) {
                $directories[$relativePath] = $remotePath;
            }
        }

        return $directories;
    }

    /**
     * Get local files keyed by relative path.
     *
     * @return array<string, SplFileInfo>
     */
    protected function localFiles(string $localDirectory): array
    {
        $root = rtrim(realpath($localDirectory) ?: $localDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($localDirectory, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        $files = [];

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            $files[str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root)))] = $file;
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
        $root = rtrim(realpath($localDirectory) ?: $localDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($localDirectory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        $directories = [];

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isDir()) {
                continue;
            }

            $directories[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root)));
        }

        sort($directories);

        return $directories;
    }

    /**
     * Get remote files keyed by relative path.
     *
     * @return array<string, string>
     */
    protected function remoteFiles(string $remoteDirectory, string $relativeDirectory = ''): array
    {
        $remotePath = $relativeDirectory === ''
            ? rtrim($remoteDirectory, '/')
            : $this->joinRemotePath($remoteDirectory, $relativeDirectory);

        if (! $this->sftp->exists($remotePath)) {
            return [];
        }

        $files = [];

        foreach ($this->sftp->files($remotePath) as $file) {
            $relativePath = ltrim($relativeDirectory . '/' . $file, '/');
            $files[$relativePath] = $this->joinRemotePath($remoteDirectory, $relativePath);
        }

        foreach ($this->sftp->directories($remotePath) as $directory) {
            $relativePath = ltrim($relativeDirectory . '/' . $directory, '/');
            $files += $this->remoteFiles($remoteDirectory, $relativePath);
        }

        ksort($files);

        return $files;
    }

    /**
     * Get remote directories keyed by relative path.
     *
     * @return array<string, string>
     */
    protected function remoteDirectories(string $remoteDirectory, string $relativeDirectory = ''): array
    {
        $remotePath = $relativeDirectory === ''
            ? rtrim($remoteDirectory, '/')
            : $this->joinRemotePath($remoteDirectory, $relativeDirectory);

        if (! $this->sftp->exists($remotePath)) {
            return [];
        }

        $directories = [];

        foreach ($this->sftp->directories($remotePath) as $directory) {
            $relativePath = ltrim($relativeDirectory . '/' . $directory, '/');
            $directories[$relativePath] = $this->joinRemotePath($remoteDirectory, $relativePath);
            $directories += $this->remoteDirectories($remoteDirectory, $relativePath);
        }

        ksort($directories);

        return $directories;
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
