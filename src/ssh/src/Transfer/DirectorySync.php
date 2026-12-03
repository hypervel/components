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
        $uploader = new Uploader($this->sftp, $this->bufferSize);

        foreach ($plan->filesToUpload() as $relativePath => $file) {
            $remotePath = $this->joinRemotePath($remoteDirectory, $relativePath);
            $this->ensureRemoteDirectory(dirname($remotePath));
            $uploaded[$relativePath] = $uploader->upload($file->getPathname(), $remotePath);
        }

        return new DirectorySyncResult(
            uploaded: $uploaded,
            skipped: $plan->skipped(),
            deleted: $planner->deleteRemoteEntries($plan),
        );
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
