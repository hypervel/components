<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Console\Command;
use Hypervel\Console\ConfirmableTrait;
use Hypervel\Console\Prohibitable;
use Hypervel\Contracts\Queue\ClearableQueue;
use Hypervel\Support\Str;
use Hypervel\Support\Stringable;
use ReflectionClass;

use function sprintf;
use function trim;

class ClearCommand extends Command
{
    use ConfirmableTrait;
    use Prohibitable;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'queue:clear
                    {connection? : The name of the queue connection to clear}
                    {--queue= : The names of the queues to clear}
                    {--force : Force the operation to run when in production}';

    /**
     * The console command description.
     */
    protected string $description = 'Delete all of the jobs from the specified queues';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $connection = $this->argumentString('connection');
        $queueName = $this->optionString('queue');

        if ($this->isProhibited()) {
            return self::FAILURE;
        }

        $config = $this->hypervel->make('config');

        // Only omission selects the default connection and that connection's configured queue.
        $connection ??= $config->string('queue.default');
        $queueName ??= $config->string("queue.connections.{$connection}.queue", 'default');

        // Queue names such as "0", "01", and "1" are distinct identifiers.
        $queues = (new Stringable($queueName))->explode(',')
            ->map(static fn (string $queue): string => trim($queue))
            ->uniqueStrict();

        if ($queues->containsStrict('')) {
            $this->fail("The queue list [{$queueName}] has an empty entry.");
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $queue = $this->hypervel->make('queue')->connection($connection);

        if (! $queue instanceof ClearableQueue) {
            $this->components->error('Clearing queues is not supported on [' . (new ReflectionClass($queue))->getShortName() . ']');

            return self::FAILURE;
        }

        $count = $queues->reduce(fn (int $carry, string $name): int => $carry + $queue->clear($name), 0);

        $this->components->info(
            sprintf('Cleared %s %s from the [%s] %s', $count, Str::plural('job', $count), $queues->implode(', '), Str::plural('queue', $queues->count()))
        );

        return self::SUCCESS;
    }
}
