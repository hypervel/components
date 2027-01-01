<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Queue\Factory;
use Hypervel\Queue\Events\QueueBusy;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Collection;
use Hypervel\Support\Stringable;
use Symfony\Component\Console\Output\OutputInterface;

use function array_merge;
use function assert;
use function explode;
use function str_contains;

/**
 * @phpstan-type MonitoredQueue array{
 *     connection: string,
 *     queue: string,
 *     size: int,
 *     pending: int,
 *     delayed: int,
 *     reserved: int,
 *     oldest_pending: null|int,
 *     status: string
 * }
 */
class MonitorCommand extends Command
{
    /**
     * The console command name.
     */
    protected ?string $signature = 'queue:monitor
                       {queues : The names of the queues to monitor}
                       {--max=1000 : The maximum number of jobs that can be on the queue before an event is dispatched}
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

        $queues = $this->parseQueues((string) $this->argument('queues'), $maximum);

        if ($this->option('json')) {
            $this->output->writeln($queues->map(fn (array $queue): array => array_merge($queue, [
                'status' => str_contains($queue['status'], 'ALERT') ? 'ALERT' : 'OK',
            ]))->toJson(), OutputInterface::OUTPUT_RAW);
        } else {
            $this->displaySizes($queues);
        }

        $this->dispatchEvents($queues);
    }

    /**
     * Parse the queues into an array of the connections and queues.
     *
     * @param int<0, max> $maximum the size at which a queue is reported as busy
     * @return Collection<int, MonitoredQueue>
     */
    protected function parseQueues(string $queues, int $maximum): Collection
    {
        return (new Stringable($queues))->explode(',')->map(function (string $queue) use ($maximum): array {
            if (str_contains($queue, ':')) {
                [$connection, $queue] = explode(':', $queue, 2);
            } else {
                $connection = $this->config->string('queue.default');
            }

            $queueConnection = $this->manager->connection($connection);

            return [
                'connection' => $connection,
                'queue' => $queue,
                'size' => $size = $queueConnection->size($queue),
                'pending' => $queueConnection->pendingSize($queue),
                'delayed' => $queueConnection->delayedSize($queue),
                'reserved' => $queueConnection->reservedSize($queue),
                'oldest_pending' => $queueConnection->creationTimeOfOldestPendingJob($queue),
                'status' => $size >= $maximum
                    ? '<fg=yellow;options=bold>ALERT</>'
                    : '<fg=green;options=bold>OK</>',
            ];
        });
    }

    /**
     * Display the queue sizes in the console.
     *
     * @param Collection<int, MonitoredQueue> $queues
     */
    protected function displaySizes(Collection $queues): void
    {
        $this->newLine();

        $this->components->twoColumnDetail('<fg=gray>Queue name</>', '<fg=gray>Size / Status</>');

        $queues->each(function (array $queue): void {
            $name = '[' . $queue['connection'] . '] ' . $queue['queue'];
            $status = '[' . $queue['size'] . '] ' . $queue['status'];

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
        });

        $this->newLine();
    }

    /**
     * Fire the monitoring events.
     *
     * @param Collection<int, MonitoredQueue> $queues
     */
    protected function dispatchEvents(Collection $queues): void
    {
        if (! $this->events->hasListeners(QueueBusy::class)) {
            return;
        }

        foreach ($queues as $queue) {
            if ($queue['status'] === '<fg=green;options=bold>OK</>') {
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
