<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

use function array_sum;
use function count;

class DirectoryUploadResult
{
    /**
     * @param array<int|string, int> $files
     */
    public function __construct(
        protected array $files = [],
    ) {
    }

    /**
     * Get uploaded files keyed by relative path.
     *
     * @return array<int|string, int>
     */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * Get the uploaded file count.
     */
    public function count(): int
    {
        return count($this->files);
    }

    /**
     * Get the total uploaded bytes.
     */
    public function bytes(): int
    {
        return array_sum($this->files);
    }
}
