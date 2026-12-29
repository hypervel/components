<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Console\Concerns;

use Hypervel\Console\View\TaskResult;
use Hypervel\Horizon\Contracts\MasterSupervisorRepository;
use Hypervel\Horizon\MasterSupervisor;
use Hypervel\Horizon\ProcessInspector;

use function posix_get_last_error;
use function posix_strerror;

trait SendsProcessSignals
{
    private function signalMasters(MasterSupervisorRepository $masters, int $signal, string $action): int
    {
        $found = false;
        $status = self::SUCCESS;

        foreach ($masters->all() as $master) {
            // Zero and negative IDs signal process groups.
            if (! MasterSupervisor::matchesLocalName($master->name) || ! ProcessInspector::isProcessId($master->pid)) {
                continue;
            }

            if (! $found) {
                $this->components->info("Sending signal {$signal} to {$action} local masters.");
                $found = true;
            }

            if (! $this->signalProcess((int) $master->pid, $signal)) {
                $status = self::FAILURE;
            }
        }

        if (! $found) {
            $this->components->info("No processes to {$action}.");
        }

        return $status;
    }

    private function signalProcess(int $processId, int $signal, bool $allowMissing = false): bool
    {
        $error = null;
        $this->components->task("Process: {$processId}", static function () use ($processId, $signal, $allowMissing, &$error): int {
            if (posix_kill($processId, $signal)) {
                return TaskResult::Success->value;
            }

            $reason = posix_get_last_error();
            if ($allowMissing && $reason === PCNTL_ESRCH) {
                return TaskResult::Skipped->value;
            }

            $error = $reason;

            return TaskResult::Failure->value;
        });

        if ($error !== null) {
            $this->components->error("Failed to signal process: {$processId} (" . posix_strerror($error) . ')');
        }

        return $error === null;
    }
}
