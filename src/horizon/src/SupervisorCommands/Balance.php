<?php

declare(strict_types=1);

namespace Hypervel\Horizon\SupervisorCommands;

use Hypervel\Horizon\Supervisor;

class Balance
{
    /**
     * Process the command.
     *
     * @param array<array-key, int> $options
     */
    public function process(Supervisor $supervisor, array $options): void
    {
        $supervisor->balance($options);
    }
}
