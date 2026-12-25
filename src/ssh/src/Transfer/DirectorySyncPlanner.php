<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use ErrorException;
use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\FileAttributes;
use Hypervel\Ssh\Sftp\Sftp;
use SplFileInfo;

use function array_diff_key;
use function array_keys;
use function array_map;
use function dirname;
use function feof;
use function fread;
use function hash_final;
use function hash_init;
use function hash_update;
use function ksort;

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
        if (! $directory->exists()) {
            return new DirectorySyncPlan($source->files, [], [], [], ['', ...array_map('strval', array_keys($source->directories))]);
        }

        $filesToUpload = $source->files;
        $files = [];
        $directories = [];
        $missingDirectories = $delete ? $source->directories : $directory->missingChildDirectories($source);
        $entries = $delete ? $this->walk($source, $directory) : $this->existingSourceFiles($source, $directory, $missingDirectories);
        foreach ($entries as $relativePath => $attributes) {
            $relativePath = (string) $relativePath;
            $remotePath = $directory->path($relativePath);
            if (isset($source->directories[$relativePath])) {
                $directory->ensureChildDirectory($remotePath, $attributes);
                unset($missingDirectories[$relativePath]);
            } elseif (isset($source->files[$relativePath])) {
                if ($this->remoteFileIsCurrent($source->files[$relativePath], $remotePath, $attributes, $checksum)) {
                    unset($filesToUpload[$relativePath]);
                }
            } elseif ($attributes->isDirectory()) {
                $directories[$relativePath] = $remotePath;
            } else {
                $files[$relativePath] = $remotePath;
            }
        }

        ksort($files);

        return new DirectorySyncPlan(
            $filesToUpload,
            array_map('strval', array_keys(array_diff_key($source->files, $filesToUpload))),
            $files,
            $directories,
            array_map('strval', array_keys($missingDirectories)),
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
    protected function remoteFileIsCurrent(SplFileInfo $localFile, string $remotePath, FileAttributes $attributes, bool $checksum): bool
    {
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
     * @return iterable<string, FileAttributes>
     */
    protected function walk(LocalDirectory $source, RemoteDirectory $directory, string $prefix = ''): iterable
    {
        foreach ($this->sftp->entries($directory->path($prefix)) as $name => $attributes) {
            $relativePath = $prefix . $name;
            if ($attributes->isDirectory() && ! isset($source->files[$relativePath])) {
                yield from $this->walk($source, $directory, $relativePath . '/');
            }

            yield $relativePath => $attributes;
        }
    }

    /**
     * Look up source files whose remote parent directory exists.
     *
     * @param array<int|string, true> $missingDirectories
     * @return iterable<string, FileAttributes>
     */
    protected function existingSourceFiles(LocalDirectory $source, RemoteDirectory $directory, array $missingDirectories): iterable
    {
        foreach ($source->files as $relativePath => $_) {
            $relativePath = (string) $relativePath;
            if (isset($missingDirectories[dirname($relativePath)])) {
                continue;
            }
            $attributes = $this->sftp->entryAttributes($directory->path($relativePath));
            if ($attributes !== null) {
                yield $relativePath => $attributes;
            }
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
                // @phpstan-ignore argument.type (fread rejects a length below one)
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
