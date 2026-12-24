<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\Contracts\SupervisorRepository;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;

use function array_diff;
use function is_int;
use function is_string;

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
        return collect(app(SupervisorRepository::class)->all())
            ->pluck('pid')
            ->pipe(function (Collection $processes) {
                foreach ($processes as $process) {
                    // The ID comes from Redis and ends up in a shell command.
                    if (static::isProcessId($process)) {
                        $processes = $processes->merge($this->exec->run('pgrep -P ' . (int) $process));
                    }
                }

                return $processes;
            })
            ->merge(
                Arr::pluck(app(MasterSupervisorRepository::class)->all(), 'pid')
            )->all();
    }

    /**
     * Determine if the given stored value is the ID of a single process.
     *
     * Zero and negative IDs address process groups, so they are refused along with anything that is not a plain number.
     * IDs above the 32-bit range are refused too, because posix_kill() throws for them.
     */
    public static function isProcessId(mixed $value): bool
    {
        return (is_int($value) || is_string($value))
            && ($processId = (int) $value) > 0
            && $processId <= 2_147_483_647
            && (string) $processId === (string) $value;
    }
}
