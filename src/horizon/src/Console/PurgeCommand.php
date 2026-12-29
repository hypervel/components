<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Console\Command;
use Hypervel\Horizon\Console\Concerns\SendsProcessSignals;
use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\Contracts\ProcessRepository;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\ProcessInspector;

use function constant;
use function is_numeric;

class PurgeCommand extends Command
{
    use SendsProcessSignals;

    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'horizon:purge
                            {--signal=SIGTERM : The signal to send to the rogue processes}';

    /**
     * The console command description.
     */
    protected string $description = 'Terminate any rogue Horizon processes';

    /**
     * Create a new command instance.
     */
    public function __construct(
        private SupervisorRepository $supervisors,
        private ProcessRepository $processes,
        private ProcessInspector $inspector
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(MasterSupervisorRepository $masters): int
    {
        $signal = is_numeric($signal = $this->option('signal'))
                        ? $signal
                        // @phpstan-ignore argument.type (a signal option without a value fails on `constant()`'s parameter type)
                        : constant($signal);
        $signal = (int) $signal;

        $status = self::SUCCESS;
        foreach ($masters->names() as $master) {
            if (MasterSupervisor::matchesLocalName($master) && ! $this->purge($master, $signal)) {
                $status = self::FAILURE;
            }
        }

        return $status;
    }

    public function purge(string $master, int $signal = SIGTERM): bool
    {
        $orphans = $this->inspector->orphaned();
        $this->processes->orphaned($master, $orphans);

        if ($orphans !== []) {
            $this->components->info("Sending signal {$signal} to orphaned processes of [{$master}].");
        }

        $success = true;
        foreach ($orphans as $processId) {
            if (! $this->signalProcess((int) $processId, $signal, allowMissing: true)) {
                $success = false;
            }
        }

        $expired = $this->processes->orphanedFor($master, $this->supervisors->longestActiveTimeout());
        if ($expired !== []) {
            $this->components->info("Sending signal {$signal} to expired processes of [{$master}].");
        }

        foreach ($expired as $processId) {
            // Never signal a process group if the stored ID is damaged.
            if (ProcessInspector::isProcessId($processId) && ! $this->signalProcess((int) $processId, $signal, allowMissing: true)) {
                $success = false;
            }

            $this->processes->forgetOrphans($master, [$processId]);
        }

        return $success;
    }
}
