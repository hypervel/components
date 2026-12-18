#!/usr/bin/env php
<?php

declare(strict_types=1);

use Hypervel\Queue\NullQueue;
use Hypervel\Support\Collection;
use Hypervel\Tests\Benchmarks\MicroBenchmark;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

$queue = new class extends NullQueue {
    /**
     * Build the payload without sending it to a queue.
     */
    public function payload(object $job): string
    {
        return $this->createPayload($job, 'default');
    }
};

$scenarios = [];
$deadline = new DateTimeImmutable('+1 hour');

foreach ([
    'none' => null,
    'scalar' => 30,
    'date' => $deadline,
    'schedule' => [10, 25, 50],
    'mixed' => [10, $deadline, 60],
    'collection' => new Collection([2, 4]),
] as $name => $backoff) {
    $job = (object) ['backoff' => $backoff];

    $scenarios["backoff-{$name}"] = static function (int $operations) use ($queue, $job): void {
        for ($index = 0; $index < $operations; ++$index) {
            $queue->getJobBackoff($job);
        }
    };

    $scenarios["payload-{$name}"] = static function (int $operations) use ($queue, $job): void {
        for ($index = 0; $index < $operations; ++$index) {
            $queue->payload($job);
        }
    };
}

MicroBenchmark::run($scenarios);
