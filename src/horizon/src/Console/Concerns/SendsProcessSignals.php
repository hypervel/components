<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console\Concerns;

use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\ProcessId;

use function posix_get_last_error;
use function posix_strerror;

trait SendsProcessSignals
{
    private function signalMasters(MasterSupervisorRepository $masters, int $signal, string $action): int
    {
        $found = false;
        $status = self::SUCCESS;

        foreach ($masters->all() as $master) {
            if (! MasterSupervisor::matchesLocalName($master->name)) {
                continue;
            }

            $processId = ProcessId::parse($master->pid);
            if ($processId === null) {
                continue;
            }

            if (! $found) {
                $this->components->info("Sending signal {$signal} to {$action} local masters.");
                $found = true;
            }

            if (! $this->signalProcess($processId, $signal)) {
                $status = self::FAILURE;
            }
        }

        if (! $found) {
            $this->components->info("No processes to {$action}.");
        }

        return $status;
    }

    private function signalProcess(int $processId, int $signal): bool
    {
        $error = null;
        $this->components->task("Process: {$processId}", static function () use ($processId, $signal, &$error): bool {
            if (posix_kill($processId, $signal)) {
                return true;
            }

            $error = posix_get_last_error();

            return false;
        });

        if ($error !== null) {
            $this->components->error("Failed to signal process: {$processId} (" . posix_strerror($error) . ')');
        }

        return $error === null;
    }
}
