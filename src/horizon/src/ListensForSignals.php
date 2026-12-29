<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use Hypervel\Support\Arr;
use Swoole\Process;

trait ListensForSignals
{
    /**
     * The pending signals that need to be processed.
     */
    protected array $pendingSignals = [];

    /**
     * Listen for incoming process signals.
     */
    protected function listenForSignals(): void
    {
        // Swoole 6.3.1 and later block pcntl_signal() inside coroutines.
        Process::signal(SIGTERM, function () {
            $this->pendingSignals['terminate'] = 'terminate';
        });

        Process::signal(SIGUSR1, function () {
            $this->pendingSignals['restart'] = 'restart';
        });

        Process::signal(SIGUSR2, function () {
            $this->pendingSignals['pause'] = 'pause';
        });

        Process::signal(SIGCONT, function () {
            $this->pendingSignals['continue'] = 'continue';
        });
    }

    /**
     * Process the pending signals.
     */
    protected function processPendingSignals(): void
    {
        while ($this->pendingSignals) {
            $signal = Arr::first($this->pendingSignals);

            $this->{$signal}();

            unset($this->pendingSignals[$signal]);
        }
    }
}
