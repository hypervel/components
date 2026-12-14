<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Tenancy\Exceptions\TenantImportException;

use function max;
use function strrpos;
use function substr;

final readonly class TenantArchiveObjectSet
{
    /**
     * Create an inspected archive-object set.
     */
    private function __construct(
        public int $objectCount,
        public int $maximumSequence,
    ) {
    }

    /**
     * Inspect one unordered archive-object path stream.
     *
     * @param iterable<string> $paths
     */
    public static function inspect(
        string $group,
        iterable $paths,
    ): self {
        return self::inspectGroups([$group], $paths)[$group];
    }

    /**
     * Inspect unordered archive-object paths for several groups in one pass.
     *
     * @param list<string> $groups
     * @param iterable<string> $paths
     * @return array<string, self>
     */
    public static function inspectGroups(
        array $groups,
        iterable $paths,
    ): array {
        $facts = [];

        foreach ($groups as $group) {
            $facts[$group] = [
                'object_count' => 0,
                'maximum_sequence' => 0,
            ];
        }

        foreach ($paths as $path) {
            $separator = strrpos($path, '/');

            if ($separator === false) {
                continue;
            }

            $group = substr($path, 0, $separator);

            if (! isset($facts[$group])) {
                continue;
            }

            $object = TenantArchiveObject::tryFromPath($group, $path);

            if ($object === null) {
                continue;
            }

            if ($facts[$group]['object_count'] === PHP_INT_MAX) {
                throw TenantImportException::invalidArchive(
                    "archive object count for [{$group}] exceeds the supported integer range",
                );
            }

            ++$facts[$group]['object_count'];
            $facts[$group]['maximum_sequence'] = max(
                $facts[$group]['maximum_sequence'],
                $object->sequence,
            );
        }

        $sets = [];

        foreach ($facts as $group => $groupFacts) {
            $sets[$group] = new self(
                objectCount: $groupFacts['object_count'],
                maximumSequence: $groupFacts['maximum_sequence'],
            );
        }

        return $sets;
    }

    /**
     * Ensure this set is the expected contiguous sequence.
     */
    public function ensureSequenceIsComplete(
        string $group,
        int $expectedObjectCount,
    ): void {
        if (
            $expectedObjectCount < 0
            || $this->objectCount !== $expectedObjectCount
            || $this->maximumSequence !== $expectedObjectCount
        ) {
            throw TenantImportException::invalidArchive(
                "archive object sequence for [{$group}] is incomplete or contains stale objects",
            );
        }
    }
}
