<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use Hypervel\Ssh\Sftp\Sftp;

class DirectorySync
{
    public function __construct(
        protected Sftp $sftp,
        protected int $bufferSize = 262144,
    ) {
    }

    /**
     * Synchronize a local directory to a remote directory.
     */
    public function sync(string $localDirectory, string $remoteDirectory, bool $delete = false, bool $checksum = false): DirectorySyncResult
    {
        $uploaded = [];
        $planner = new DirectorySyncPlanner($this->sftp, $this->bufferSize);
        $plan = $planner->plan($localDirectory, $remoteDirectory, $delete, $checksum);
        $directory = new RemoteDirectory($this->sftp, $remoteDirectory);
        $uploader = new Uploader($this->sftp, $this->bufferSize);

        foreach ($plan->filesToUpload() as $relativePath => $file) {
            $remotePath = $directory->file((string) $relativePath, createDirectories: true);
            $uploaded[$relativePath] = $uploader->upload($file->getPathname(), $remotePath);
        }

        return new DirectorySyncResult(
            uploaded: $uploaded,
            skipped: $plan->skipped(),
            deleted: $planner->deleteRemoteEntries($plan),
        );
    }
}
