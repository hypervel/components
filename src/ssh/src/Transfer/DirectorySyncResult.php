<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Transfer;

class DirectorySyncResult
{
    /**
     * @param array<string, int> $uploaded
     * @param array<int, string> $skipped
     * @param array<int, string> $deleted
     */
    public function __construct(
        protected array $uploaded = [],
        protected array $skipped = [],
        protected array $deleted = [],
    ) {
    }

    /**
     * Get uploaded files keyed by relative path.
     *
     * @return array<string, int>
     */
    public function uploaded(): array
    {
        return $this->uploaded;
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
     * Get deleted remote relative paths.
     *
     * @return array<int, string>
     */
    public function deleted(): array
    {
        return $this->deleted;
    }

    /**
     * Get uploaded bytes.
     */
    public function bytes(): int
    {
        return array_sum($this->uploaded);
    }
}
