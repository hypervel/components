<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Console\Command;
use Hypervel\Horizon\Console\Concerns\SendsProcessSignals;
use Hypervel\Horizon\Contracts\MasterSupervisorRepository;

class ContinueCommand extends Command
{
    use SendsProcessSignals;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'horizon:continue';

    /**
     * The console command description.
     */
    protected string $description = 'Instruct the master supervisor to continue processing jobs';

    /**
     * Execute the console command.
     */
    public function handle(MasterSupervisorRepository $masters): int
    {
        return $this->signalMasters($masters, SIGCONT, 'continue');
    }
}
