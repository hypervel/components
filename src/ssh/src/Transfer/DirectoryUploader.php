<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use Hypervel\Ssh\Sftp\Sftp;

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
        $source = new LocalDirectory($localDirectory);
        $directory = new RemoteDirectory($this->sftp, $remoteDirectory);
        $directory->prepare($source);
        $uploaded = [];

        foreach ($source->files as $relativePath => $file) {
            $remotePath = $directory->path((string) $relativePath);
            $uploaded[$relativePath] = $this->uploader->upload($file->getPathname(), $remotePath);
        }

        return new DirectoryUploadResult($uploaded);
    }
}
