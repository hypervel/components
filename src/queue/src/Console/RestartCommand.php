<?php

declare(strict_types=1);

namespace Hypervel\Queue\Console;

use Hypervel\Cache\CacheManager;
use Hypervel\Console\Command;
use Hypervel\Queue\Queue;
use Hypervel\Queue\Worker;
use Hypervel\Support\InteractsWithTime;

class RestartCommand extends Command
{
    use InteractsWithTime;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'queue:restart';

    /**
     * The console command description.
     */
    protected string $description = 'Restart queue worker daemons after their current job';

    /**
     * Create a new queue restart command.
     */
    public function __construct(
        private readonly CacheManager $cache
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! Worker::$restartable) {
            $this->components->error('Queue restarting is currently disabled.');

            return self::FAILURE;
        }

        $this->cache->coordinationStore()->put(Queue::protocol()->restartSignalKey, $this->currentTime(), ttl: null);

        $this->components->info('Broadcasting queue restart signal.');

        return self::SUCCESS;
    }
}
