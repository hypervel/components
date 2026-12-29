<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Console\Command;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\ProcessInspector;
use stdClass;

use function array_find;
use function posix_get_last_error;
use function posix_strerror;

class PauseSupervisorCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'horizon:pause-supervisor
                            {name : The name of the supervisor to pause}';

    /**
     * The console command description.
     */
    protected string $description = 'Pause a supervisor';

    /**
     * Execute the console command.
     */
    public function handle(SupervisorRepository $supervisors): int
    {
        $name = $this->argument('name');
        $processId = array_find(
            $supervisors->all(),
            static fn (stdClass $supervisor): bool => MasterSupervisor::matchesLocalName($supervisor->name, $name),
        )?->pid;

        // A damaged ID from Redis is never signaled: zero and negative IDs address process groups.
        if (! ProcessInspector::isProcessId($processId)) {
            $this->components->error('Failed to find a supervisor with this name');

            return self::FAILURE;
        }

        $processId = (int) $processId;

        $this->components->info("Sending USR2 signal to process: {$processId}");

        if (! posix_kill($processId, SIGUSR2)) {
            $this->components->error("Failed to send USR2 signal to process: {$processId} (" . posix_strerror(posix_get_last_error()) . ')');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
