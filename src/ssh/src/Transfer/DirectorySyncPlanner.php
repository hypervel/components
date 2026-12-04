<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use ErrorException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\Sftp;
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
    public function plan(LocalDirectory $source, RemoteDirectory $directory, bool $delete = false, bool $checksum = false): DirectorySyncPlan
    {
        $filesToUpload = [];
        $skipped = [];

        foreach ($source->files as $relativePath => $file) {
            $relativePath = (string) $relativePath;
            $remotePath = $directory->path($relativePath);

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
        foreach ($this->walk($directory) as $relativePath => $isDirectory) {
            $remotePath = $directory->path($relativePath);
            if ($isDirectory && ! isset($source->directories[$relativePath])) {
                $directories[$relativePath] = $remotePath;
            } elseif (! $isDirectory && ! isset($source->files[$relativePath])) {
                $files[$relativePath] = $remotePath;
            }
        }

        ksort($files);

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
     * Walk the remote tree, yielding directories after their children for deletion.
     *
     * @return iterable<string, bool>
     */
    protected function walk(RemoteDirectory $directory, string $prefix = ''): iterable
    {
        foreach ($this->sftp->entries($directory->path($prefix)) as $name => $attributes) {
            $relativePath = $prefix . $name;
            if ($attributes->isDirectory()) {
                yield from $this->walk($directory, $relativePath . '/');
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
}
