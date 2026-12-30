<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Coroutine\SignalRegistry;
use Hypervel\Horizon\Contracts\Pausable;
use Hypervel\Horizon\Contracts\Restartable;
use Hypervel\Horizon\Contracts\Terminable;

use function array_first;
use function array_keys;

/**
 * @phpstan-require-implements Pausable
 * @phpstan-require-implements Restartable
 * @phpstan-require-implements Terminable
 */
trait ListensForSignals
{
    private const array SIGNAL_ACTIONS = [
        SIGTERM => 'terminate',
        SIGQUIT => 'terminate',
        SIGUSR1 => 'restart',
        SIGUSR2 => 'pause',
        SIGCONT => 'continue',
    ];

    /**
     * The pending signals that need to be processed.
     *
     * @var array<string, string>
     */
    protected array $pendingSignals = [];

    private bool $waitForWorkers = false;

    /**
     * Listen for incoming process signals.
     */
    protected function listenForSignals(): void
    {
        app(SignalRegistry::class)->register($this, array_keys(self::SIGNAL_ACTIONS), function (int $signal): void {
            if ($signal === SIGQUIT) {
                $this->waitForWorkers = true;
            }

            $action = self::SIGNAL_ACTIONS[$signal];
            $this->pendingSignals[$action] = $action;
        });
    }

    /**
     * Release this process's signal handlers when monitoring ends.
     */
    protected function stopListeningForSignals(): void
    {
        app(SignalRegistry::class)->unregister($this);
    }

    /**
     * Process the pending signals.
     */
    protected function processPendingSignals(): void
    {
        while ($this->pendingSignals) {
            $signal = array_first($this->pendingSignals);

            $this->{$signal}();

            unset($this->pendingSignals[$signal]);
        }
    }
}
