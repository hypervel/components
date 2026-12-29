<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console;

use Hypervel\Console\Command;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use stdClass;

use function array_find;

class SupervisorStatusCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected ?string $signature = 'horizon:supervisor-status
                            {name : The name of the supervisor}';

    /**
     * The console command description.
     */
    protected string $description = 'Show the status for a given supervisor';

    /**
     * Execute the console command.
     */
    public function handle(SupervisorRepository $supervisors): int
    {
        $name = $this->argument('name');

        $supervisorStatus = array_find(
            $supervisors->all(),
            static fn (stdClass $supervisor): bool => MasterSupervisor::matchesLocalName($supervisor->name, $name),
        )?->status;

        if ($supervisorStatus === null) {
            $this->components->error('Unable to find a supervisor with this name.');

            return self::FAILURE;
        }

        $this->components->info("{$name} is {$supervisorStatus}");

        return self::SUCCESS;
    }
}
