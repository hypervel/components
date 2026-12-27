<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Queue\Data;

use Hypervel\Bus\Batch;
use Hypervel\Bus\PendingBatch;
use Hypervel\Contracts\Bus\QueueingDispatcher;
use Hypervel\Contracts\Queue\ShouldQueue;
use Hypervel\Support\Facades\Bus;

Bus::batch([
    new BatchableJobWithCancellationCheck(),
    new RegularJob(1),
]);

// Chains within a batch are nested arrays and need the trait too.
Bus::batch([
    [
        new BatchableJobWithCancellationCheck(),
        new RegularJob(2),
    ],
]);

// Not flagged: every job uses Batchable.
Bus::batch([
    new BatchableJobWithCancellationCheck(),
    new BatchableJobWithoutCancellationCheck(),
]);

// Not flagged: uses Batchable, though it is not a queued job.
Bus::batch([
    new BatchableNonQueuedClass(),
]);

// The variable retains the concrete job type.
/** @var list<RegularJob> $jobs */
$jobs = [];

Bus::batch($jobs);

// Closures and nested batches are exempt. An interface can represent a job
// that already uses the trait.
class SyncReport
{
    public function handle(): void
    {
    }
}

Bus::batch([
    new SyncReport(),
    static function (): void {
    },
]);

function batchQueuedJob(ShouldQueue $job): void
{
    Bus::batch([$job]);
}

// Adding a job to an existing batch also requires the trait.
// Bulk dispatch does not create a batch.
/** @param list<RegularJob> $regularJobs */
function batchJobs(QueueingDispatcher $dispatcher, PendingBatch $pendingBatch, ?Batch $batch, array $regularJobs): void
{
    Bus::batch(new RegularJob(3));
    $dispatcher->batch([new RegularJob(4)]);
    $pendingBatch->add(new RegularJob(5));
    $batch?->add([
        new RegularJob(6),
        static function (): void {
        },
    ]);
    Bus::bulk([new RegularJob(7)]);
    Bus::batch([...$regularJobs]);
}

// Check each job in a variable holding a list or chain,
// even when the call site contains no literal array.
function batchVariables(): void
{
    $chain = [new RegularJob(8)];
    $jobs = [new BatchableJobWithCancellationCheck(), new RegularJob(9), new RegularJob(10)];

    Bus::batch([$chain]);
    Bus::batch($jobs);
}

// Report the entry only if every possible job lacks the trait.
/**
 * @param RegularJob|list<RegularJob> $regularEntry
 * @param BatchableJobWithCancellationCheck|list<RegularJob> $mixedEntry
 */
function batchJobOrChainEntries(RegularJob|array $regularEntry, BatchableJobWithCancellationCheck|array $mixedEntry): void
{
    Bus::batch([$regularEntry]);
    Bus::batch([$mixedEntry]);
}

// An entry can have multiple paths but receives only one diagnostic.
/**
 * @param RegularJob|array{BatchableJobWithCancellationCheck, RegularJob} $chainedEntry
 * @param array{RegularJob}|array{BatchableJobWithCancellationCheck} $chainChoice
 * @param array{SyncReport}|array{BatchableJobWithCancellationCheck, RegularJob} $nonBatchableChains
 * @param RegularJob|array{BatchableJobWithCancellationCheck, RegularJob} $jobOrJobs
 */
function batchEntryPaths(RegularJob|array $chainedEntry, array $chainChoice, array $nonBatchableChains, RegularJob|array $jobOrJobs): void
{
    Bus::batch([$chainedEntry]);
    Bus::batch([$chainChoice]);
    Bus::batch([$nonBatchableChains]);
    Bus::batch($jobOrJobs);
}

// Every possible list must contain a job missing the trait before reporting.
/**
 * @param array{RegularJob, RegularJob}|array{BatchableJobWithCancellationCheck} $choices
 * @param array{RegularJob}|array{SyncReport} $nonBatchableChoices
 */
function batchListChoices(array $choices, array $nonBatchableChoices): void
{
    Bus::batch($choices);
    Bus::batch([...$choices]);
    Bus::batch($nonBatchableChoices);
    Bus::batch([...$nonBatchableChoices]);
}
