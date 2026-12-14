<?php

declare(strict_types=1);

namespace Hypervel\Horizon\SupervisorCommands;

use Hypervel\Horizon\Supervisor;

class Scale
{
    /**
     * Process the command.
     *
     * @param array{scale: int, ...} $options
     */
    public function process(Supervisor $supervisor, array $options): void
    {
        $supervisor->scale($options['scale']);
    }
}
