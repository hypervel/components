<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use Hypervel\Ssh\Sftp\Sftp;

class DirectorySync
{
    protected Uploader $uploader;

    public function __construct(
        protected Sftp $sftp,
        protected int $bufferSize = 262144,
        ?Uploader $uploader = null,
    ) {
        $this->uploader = $uploader ?? new Uploader($sftp, $bufferSize);
    }

    /**
     * Synchronize a local directory to a remote directory.
     */
    public function sync(string $localDirectory, string $remoteDirectory, bool $delete = false, bool $checksum = false): DirectorySyncResult
    {
        $uploaded = [];
        $planner = new DirectorySyncPlanner($this->sftp, $this->bufferSize);
        $source = new LocalDirectory($localDirectory);
        $directory = new RemoteDirectory($this->sftp, $remoteDirectory);
        $plan = $planner->plan($source, $directory, $delete, $checksum);
        $directory->createDirectories($plan->directoriesToCreate());

        foreach ($plan->filesToUpload() as $relativePath => $file) {
            $remotePath = $directory->path((string) $relativePath);
            $uploaded[$relativePath] = $this->uploader->upload($file->getPathname(), $remotePath);
        }

        return new DirectorySyncResult(
            uploaded: $uploaded,
            skipped: $plan->skipped(),
            deleted: $planner->deleteRemoteEntries($plan),
        );
    }
}
