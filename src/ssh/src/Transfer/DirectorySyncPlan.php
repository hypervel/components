<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use SplFileInfo;

class DirectorySyncPlan
{
    /**
     * @param array<int|string, SplFileInfo> $filesToUpload
     * @param array<int, string> $skipped
     * @param array<int|string, string> $filesToDelete
     * @param array<int|string, string> $directoriesToDelete
     */
    public function __construct(
        protected array $filesToUpload,
        protected array $skipped,
        protected array $filesToDelete,
        protected array $directoriesToDelete,
    ) {
    }

    /**
     * Get local files that should be uploaded, keyed by relative path.
     *
     * @return array<int|string, SplFileInfo>
     */
    public function filesToUpload(): array
    {
        return $this->filesToUpload;
    }

    /**
     * Get skipped relative paths.
     *
     * @return array<int, string>
     */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /**
     * Get remote files to delete, keyed by relative path.
     *
     * @return array<int|string, string>
     */
    public function filesToDelete(): array
    {
        return $this->filesToDelete;
    }

    /**
     * Get remote directories to delete, keyed by relative path.
     *
     * @return array<int|string, string>
     */
    public function directoriesToDelete(): array
    {
        return $this->directoriesToDelete;
    }
}
