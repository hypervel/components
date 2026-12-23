<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\Contracts\SupervisorRepository;

use function array_column;
use function array_diff;
use function array_merge;
use function array_push;

class ProcessInspector
{
    /**
     * Create a new process inspector instance.
     *
     * @param Exec $exec the command executor
     */
    public function __construct(
        public Exec $exec
    ) {
    }

    /**
     * Get the IDs of all Horizon processes running on the system.
     *
     * @return array<int, string>
     */
    public function current(): array
    {
        return array_diff(
            $this->exec->run('pgrep -f [h]orizon'),
            $this->exec->run('pgrep -f horizon:purge')
        );
    }

    /**
     * Get an array of running Horizon processes that can't be accounted for.
     *
     * @return array<int, string>
     */
    public function orphaned(): array
    {
        return array_diff($this->current(), $this->monitoring());
    }

    /**
     * Get all of the process IDs Horizon is actively monitoring.
     *
     * @return list<int|string>
     */
    public function monitoring(): array
    {
        $supervisors = array_column(app(SupervisorRepository::class)->all(), 'pid');
        $processes = $supervisors;

        foreach ($supervisors as $processId) {
            array_push($processes, ...$this->exec->run('pgrep -P ' . $processId));
        }

        return array_merge($processes, array_column(app(MasterSupervisorRepository::class)->all(), 'pid'));
    }
}
