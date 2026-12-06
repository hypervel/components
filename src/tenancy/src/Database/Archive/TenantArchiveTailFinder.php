<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Contracts\Filesystem\Filesystem;

use function intdiv;

class TenantArchiveTailFinder
{
    /**
     * Find the apparent highest archive-object sequence.
     */
    public function find(
        Filesystem $disk,
        string $prefix,
        string $group,
    ): int {
        if (! $this->exists($disk, $prefix, $group, 1)) {
            return 0;
        }

        $present = 1;
        $missing = 2;

        while ($this->exists($disk, $prefix, $group, $missing)) {
            $present = $missing;

            if ($missing === PHP_INT_MAX) {
                return $missing;
            }

            $missing = $missing > intdiv(PHP_INT_MAX, 2)
                ? PHP_INT_MAX
                : $missing * 2;
        }

        while ($present + 1 < $missing) {
            $candidate = $present + intdiv($missing - $present, 2);

            if ($this->exists($disk, $prefix, $group, $candidate)) {
                $present = $candidate;
            } else {
                $missing = $candidate;
            }
        }

        return $present;
    }

    /**
     * Determine whether one directly addressed archive object exists.
     */
    protected function exists(
        Filesystem $disk,
        string $prefix,
        string $group,
        int $sequence,
    ): bool {
        $object = TenantArchiveObject::create($group, $sequence);

        return $disk->exists("{$prefix}/{$object->path}");
    }
}
