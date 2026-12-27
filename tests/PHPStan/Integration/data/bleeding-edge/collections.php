<?php

namespace BleedingEdgeCollectionsIntegration;

use Hypervel\Support\Collection;

/** @param Collection<int, int> $ints */
function takeInts(Collection $ints): void
{
}

/** @return Collection<int, string> */
function names(): Collection
{
    $names = collect();
    $names->push('Taylor');

    return $names;
}

// The empty collection has no declared value type. PHPStan infers it from push(),
// so takeInts() must reject the resulting string collection.

function wrongValue(): void
{
    $ints = collect();
    $ints->push('one');
    takeInts($ints);
}
