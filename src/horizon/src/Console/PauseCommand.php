<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Console\Command;
use Hypervel\Horizon\Console\Concerns\SendsProcessSignals;
use Hypervel\Horizon\Contracts\MasterSupervisorRepository;

class PauseCommand extends Command
{
    use SendsProcessSignals;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'horizon:pause';

    /**
     * The console command description.
     */
    protected string $description = 'Pause the master supervisor';

    /**
     * Execute the console command.
     */
    public function handle(MasterSupervisorRepository $masters): int
    {
        return $this->signalMasters($masters, SIGUSR2, 'pause');
    }
}
