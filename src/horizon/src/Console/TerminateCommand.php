<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Console\Command;
use Hypervel\Contracts\Cache\Factory as CacheFactory;
use Hypervel\Horizon\Console\Concerns\SendsProcessSignals;
use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Queue\Queue;
use Hypervel\Support\InteractsWithTime;

class TerminateCommand extends Command
{
    use InteractsWithTime;
    use SendsProcessSignals;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'horizon:terminate
                            {--wait : Keep supervisors running until their workers finish even with fast termination enabled}';

    /**
     * The console command description.
     */
    protected string $description = 'Terminate the master supervisor so it can be restarted';

    /**
     * Execute the console command.
     */
    public function handle(CacheFactory $cache, MasterSupervisorRepository $masters): int
    {
        $status = $this->signalMasters($masters, $this->option('wait') ? SIGQUIT : SIGTERM, 'terminate');

        $cache->store()->put(Queue::protocol()->restartSignalKey, $this->currentTime(), ttl: null);

        return $status;
    }
}
