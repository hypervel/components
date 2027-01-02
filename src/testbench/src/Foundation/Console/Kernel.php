<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Console;

use Hypervel\Foundation\Console\Kernel as ConsoleKernel;
use Symfony\Component\Console\Input\InputInterface;

abstract class Kernel extends ConsoleKernel
{
    /**
     * Terminate the application.
     */
    public function terminate(InputInterface $input, int $status): void
    {
        parent::terminate($input, $status);

        TerminatingConsole::handle();
    }
}
