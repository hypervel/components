<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Support\Collection;

use function array_merge;
use function in_array;

class IncomingDumpEntry extends IncomingEntry
{
    /**
     * Determine if the incoming entry is an exception.
     */
    public function isDump(): bool
    {
        return true;
    }

    /**
     * Assign entry point parameters from the given batch entries.
     *
     * @param array<int, IncomingEntry> $batch
     */
    public function assignEntryPointFromBatch(array $batch): void
    {
        $entryPoint = Collection::make($batch)->first(function ($entry) {
            return in_array($entry->type, [EntryType::REQUEST, EntryType::JOB, EntryType::COMMAND]);
        });

        if (! $entryPoint) {
            return;
        }

        // @phpstan-ignore argument.type (an incoming entry's content is an array until the repository stores it)
        $this->content = array_merge($this->content, [
            'entry_point_type' => $entryPoint->type,
            'entry_point_uuid' => $entryPoint->uuid,
            'entry_point_description' => $this->entryPointDescription($entryPoint),
        ]);
    }

    /**
     * Description for the entry point.
     */
    private function entryPointDescription(IncomingEntry $entryPoint): string
    {
        switch ($entryPoint->type) {
            case EntryType::REQUEST:
                // @phpstan-ignore offsetAccess.notFound (an incoming entry's content is an array until the repository stores it), offsetAccess.notFound (an incoming entry's content is an array until the repository stores it)
                return $entryPoint->content['method'] . ' ' . $entryPoint->content['uri'];
            case EntryType::JOB:
                // @phpstan-ignore offsetAccess.notFound (an incoming entry's content is an array until the repository stores it)
                return $entryPoint->content['name'];
            case EntryType::COMMAND:
                // @phpstan-ignore offsetAccess.notFound (an incoming entry's content is an array until the repository stores it)
                return $entryPoint->content['command'];
        }

        return '';
    }
}
