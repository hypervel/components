<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Coroutine\SignalRegistry;
use Hypervel\Horizon\Contracts\Pausable;
use Hypervel\Horizon\Contracts\Restartable;
use Hypervel\Horizon\Contracts\Terminable;

use function array_first;

/**
 * @phpstan-require-implements Pausable
 * @phpstan-require-implements Restartable
 * @phpstan-require-implements Terminable
 */
trait ListensForSignals
{
    protected const array HANDLED_SIGNALS = [
        SIGTERM,
        SIGUSR1,
        SIGUSR2,
        SIGCONT,
    ];

    /**
     * The pending signals that need to be processed.
     *
     * @var array<string, string>
     */
    protected array $pendingSignals = [];

    /**
     * Listen for incoming process signals.
     */
    protected function listenForSignals(): void
    {
        app(SignalRegistry::class)->register($this, self::HANDLED_SIGNALS, function (int $signal): void {
            $action = [
                SIGTERM => 'terminate',
                SIGUSR1 => 'restart',
                SIGUSR2 => 'pause',
                SIGCONT => 'continue',
            ][$signal];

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
