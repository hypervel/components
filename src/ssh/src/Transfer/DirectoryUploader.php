<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use Hypervel\Ssh\Exceptions\SftpException;
use Hypervel\Ssh\Sftp\Sftp;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class DirectoryUploader
{
    public function __construct(
        protected Sftp $sftp,
        protected int $bufferSize = 262144,
    ) {
    }

    /**
     * Upload a local directory recursively.
     */
    public function upload(string $localDirectory, string $remoteDirectory): DirectoryUploadResult
    {
        if (! is_dir($localDirectory)) {
            throw new SftpException("Local directory [{$localDirectory}] does not exist.");
        }

        $uploaded = [];
        $uploader = new Uploader($this->sftp, $this->bufferSize);

        foreach ($this->localFiles($localDirectory) as $relativePath => $file) {
            $remotePath = $this->joinRemotePath($remoteDirectory, $relativePath);
            $this->ensureRemoteDirectory(dirname($remotePath));

            $uploaded[$relativePath] = $uploader->upload($file->getPathname(), $remotePath);
        }

        return new DirectoryUploadResult($uploaded);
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
     * Ensure a remote directory exists.
     */
    protected function ensureRemoteDirectory(string $remoteDirectory): void
    {
        if ($remoteDirectory === '.' || $remoteDirectory === '/') {
            return;
        }

        $parts = array_filter(explode('/', trim($remoteDirectory, '/')), fn (string $part): bool => $part !== '');
        $path = str_starts_with($remoteDirectory, '/') ? '' : '.';

        foreach ($parts as $part) {
            $path = $path === '' ? "/{$part}" : "{$path}/{$part}";

            if (! $this->sftp->exists($path)) {
                $this->sftp->makeDirectory($path);
            }
        }
    }

    /**
     * Join a remote directory and relative path.
     */
    protected function joinRemotePath(string $remoteDirectory, string $relativePath): string
    {
        return rtrim($remoteDirectory, '/') . '/' . ltrim($relativePath, '/');
    }
}
