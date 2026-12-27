<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Queue\Data;

use Hypervel\Bus\Batch;
use Hypervel\Support\Facades\Bus;
use Hypervel\Support\Facades\Queue;

Bus::batch([
    new UniqueJobWithUniqueForProperty(),
    new RegularJob(1),
]);

Bus::bulk([
    new UniqueJobWithUniqueForMethod(),
]);

Queue::bulk([
    new UniqueJobWithUniqueForProperty(),
]);

// Chains within a batch are nested arrays and are inspected too.
Bus::batch([
    [
        new RegularJob(1),
        new UniqueJobWithUniqueForProperty(),
    ],
]);

// Not flagged: none of these are ShouldBeUnique.
Bus::batch([
    new RegularJob(1),
    new RegularJob(2),
]);

// Not flagged: dispatching a unique job on its own is the supported path.
UniqueJobWithUniqueForProperty::dispatch();

/** @var list<UniqueJobWithUniqueForProperty> $jobs */
$jobs = [];

Bus::batch($jobs);

// Named arguments in a different order than the parameters.
Queue::bulk(queue: 'default', jobs: [
    new UniqueJobWithUniqueForProperty(),
]);

// Adding even one job to a batch bypasses its lock.
Bus::batch(new UniqueJobWithUniqueForProperty());

function addUniqueJobToBatch(Batch $batch): void
{
    $batch->add([new UniqueJobWithUniqueForMethod()]);
}

// A unique job passed as bulk() data is never dispatched.
function batchAndBulkUniqueJobs(): void
{
    $chain = [new UniqueJobWithUniqueForProperty()];

    Bus::batch([$chain]);
    Queue::bulk(data: new UniqueJobWithUniqueForProperty(), jobs: [new RegularJob(1)]);
}

// A single possible unique job is enough to flag a chain.
/** @param RegularJob|list<UniqueJobWithUniqueForProperty> $entry */
function batchUniqueJobOrChainEntry(RegularJob|array $entry): void
{
    Bus::batch([$entry]);
}

// Report each choice once, listing the possible unique jobs.
/** @param array{RegularJob}|array{UniqueJobWithUniqueForMethod, UniqueJobWithUniqueForProperty} $chains */
function batchUniqueChainChoice(array $chains): void
{
    Bus::batch([$chains]);
    Bus::batch($chains);
    Bus::batch([...$chains]);
}
