<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Console\Command;
use Hypervel\Console\ConfirmableTrait;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Queue\ClearableQueue;
use Hypervel\Contracts\Queue\Queue as QueueContract;
use Hypervel\Horizon\Contracts\JobRepository;
use Hypervel\Horizon\RedisQueue;
use Hypervel\Queue\QueueManager;
use Hypervel\Queue\QueuePoolProxy;
use Hypervel\Support\Str;
use ReflectionClass;

use function array_first;
use function trim;

class ClearCommand extends Command
{
    use ConfirmableTrait;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'horizon:clear
                            {connection? : The name of the queue connection}
                            {--queue= : The name of the queue to clear}
                            {--force : Force the operation to run when in production}';

    /**
     * The console command description.
     */
    protected string $description = 'Delete all of the jobs from the specified queue';

    /**
     * Execute the console command.
     */
    public function handle(JobRepository $jobRepository, QueueManager $manager, Repository $config): ?int
    {
        $connection = $this->argumentString('connection');
        $queue = $this->optionString('queue');

        // Only omission selects the default connection and that connection's configured queue.
        $connection ??= array_first($config->array('horizon.defaults', []))['connection'] ?? 'redis';
        $queue ??= $config->string("queue.connections.{$connection}.queue", 'default');

        // The queue manager reads a blank name as its own default, which is not the configured target.
        if (trim($connection) === '' || trim($queue) === '') {
            $this->fail('The configured Horizon connection and its queue must not be blank.');
        }

        if (! $this->confirmToProceed()) {
            return 1;
        }
        $queueConnection = $manager->connection($connection);

        if (! $queueConnection instanceof ClearableQueue) {
            $this->components->error('Clearing queues is not supported on [' . (new ReflectionClass($queueConnection))->getShortName() . ']');

            return 1;
        }

        // Horizon records the forwarded destination; clear still needs the original
        // queue name so the destination is not forwarded a second time.
        if (($purgeQueue = $this->resolveHorizonPurgeQueue($queueConnection, $queue)) !== null) {
            $jobRepository->purge($purgeQueue, $queueConnection->getConnectionName());
        }

        $count = $queueConnection->clear($queue);

        $this->components->info('Cleared ' . $count . ' jobs from the [' . $queue . '] queue.');

        return 0;
    }

    /**
     * Resolve the Horizon queue name to purge when backed by Horizon's Redis queue.
     */
    protected function resolveHorizonPurgeQueue(QueueContract $queueConnection, string $queue): ?string
    {
        $resolveQueue = static fn (QueueContract $connection): ?string => $connection instanceof RedisQueue
            ? Str::replaceFirst('queues:', '', $connection->getQueue($queue))
            : null;

        return $queueConnection instanceof QueuePoolProxy
            ? $queueConnection->withBorrowedQueue($resolveQueue)
            : $resolveQueue($queueConnection);
    }
}
