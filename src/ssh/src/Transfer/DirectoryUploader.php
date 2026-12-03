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
    protected Uploader $uploader;

    public function __construct(
        protected Sftp $sftp,
        int $bufferSize = 262144,
        ?Uploader $uploader = null,
    ) {
        $this->uploader = $uploader ?? new Uploader($sftp, $bufferSize);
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
        $directory = new RemoteDirectory($this->sftp, $remoteDirectory);

        foreach ($this->localFiles($localDirectory) as $relativePath => $file) {
            $remotePath = $directory->file((string) $relativePath, createDirectories: true);

            $uploaded[$relativePath] = $this->uploader->upload($file->getPathname(), $remotePath);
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
}
