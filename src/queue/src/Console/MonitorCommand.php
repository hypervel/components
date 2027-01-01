<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Queue\Factory;
use Hypervel\Queue\Console\Concerns\ParsesQueue;
use Hypervel\Queue\Events\QueueBusy;
use Hypervel\Support\CarbonImmutable;
use Symfony\Component\Console\Output\OutputInterface;

use function assert;
use function explode;
use function json_encode;

/**
 * @phpstan-type MonitoredQueue array{
 *     connection: string,
 *     queue: string,
 *     size: int,
 *     pending: int,
 *     delayed: int,
 *     reserved: int,
 *     oldest_pending: null|int,
 *     status: 'ALERT'|'OK'
 * }
 */
class MonitorCommand extends Command
{
    use ParsesQueue;

    /**
     * The console command name.
     */
    protected ?string $signature = 'queue:monitor
                       {queues : The names of the queues to monitor}
                       {--max=1000 : The number of jobs on a queue at or above which an event is dispatched}
                       {--json : Output the queue size as JSON}';

    /**
     * The console command description.
     */
    protected string $description = 'Monitor the size of the specified queues';

    /**
     * Create a new queue monitor command.
     */
    public function __construct(
        protected Factory $manager,
        protected Dispatcher $events,
        protected Repository $config,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        // Read the threshold before any queue is queried, so a bad value cannot raise a false alert.
        $maximum = $this->optionInteger('max');
        assert($maximum !== null);

        $names = $this->argumentString('queues');
        assert($names !== null);

        $queues = $this->parseQueues($names, $maximum);

        if ($this->option('json')) {
            $this->output->writeln(json_encode($queues, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $this->displaySizes($queues);
        }

        $this->dispatchEvents($queues);
    }

    /**
     * Parse the queues into an array of the connections and queues.
     *
     * @param int<0, max> $maximum the size at which a queue is reported as busy
     * @return list<MonitoredQueue>
     */
    protected function parseQueues(string $queues, int $maximum): array
    {
        $defaultConnection = $this->config->string('queue.default');
        $targets = [];

        // The whole list is checked before any queue is read, so a typo cannot report part of it.
        foreach (explode(',', $queues) as $target) {
            $targets[] = $this->parseQueue($target, $defaultConnection);
        }

        $measured = [];

        foreach ($targets as [$connection, $queue]) {
            $queueConnection = $this->manager->connection($connection);
            $size = $queueConnection->size($queue);

            $measured[] = [
                'connection' => $connection,
                'queue' => $queue,
                'size' => $size,
                'pending' => $queueConnection->pendingSize($queue),
                'delayed' => $queueConnection->delayedSize($queue),
                'reserved' => $queueConnection->reservedSize($queue),
                'oldest_pending' => $queueConnection->creationTimeOfOldestPendingJob($queue),
                'status' => $size >= $maximum ? 'ALERT' : 'OK',
            ];
        }

        return $measured;
    }

    /**
     * Display the queue sizes in the console.
     *
     * @param list<MonitoredQueue> $queues
     */
    protected function displaySizes(array $queues): void
    {
        $this->newLine();

        $this->components->twoColumnDetail('<fg=gray>Queue name</>', '<fg=gray>Size / Status</>');

        foreach ($queues as $queue) {
            $name = '[' . $queue['connection'] . '] ' . $queue['queue'];
            $status = '[' . $queue['size'] . '] ' . ($queue['status'] === 'ALERT'
                ? '<fg=yellow;options=bold>ALERT</>'
                : '<fg=green;options=bold>OK</>');

            $this->components->twoColumnDetail($name, $status);
            $this->components->twoColumnDetail('Pending jobs', $queue['pending']);
            $this->components->twoColumnDetail('Delayed jobs', $queue['delayed']);
            $this->components->twoColumnDetail('Reserved jobs', $queue['reserved']);
            $this->components->twoColumnDetail(
                'Oldest pending job',
                $queue['oldest_pending'] !== null
                    ? CarbonImmutable::createFromTimestamp($queue['oldest_pending'])->diffForHumans()
                    : 'N/A',
            );
            $this->line('');
        }

        $this->newLine();
    }

    /**
     * Fire the monitoring events.
     *
     * @param list<MonitoredQueue> $queues
     */
    protected function dispatchEvents(array $queues): void
    {
        if (! $this->events->hasListeners(QueueBusy::class)) {
            return;
        }

        foreach ($queues as $queue) {
            if ($queue['status'] === 'OK') {
                continue;
            }

            $this->events->dispatch(
                new QueueBusy(
                    $queue['connection'],
                    $queue['queue'],
                    $queue['size'],
                )
            );
        }
    }
}
