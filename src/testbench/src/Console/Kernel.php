<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Console;

use Hypervel\Testbench\Foundation\Console\Kernel as ConsoleKernel;
use Throwable;

use function get_class;

final class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array<int, class-string>
     */
    protected array $commands = [];

    /**
     * Report the exception to the exception handler.
     *
     * @param array<array-key, mixed> $context
     *
     * @throws Throwable
     */
    protected function reportException(Throwable $e, array $context = []): void
    {
        throw $e;
    }

    /**
     * Determine if the kernel should discover commands.
     */
    protected function shouldDiscoverCommands(): bool
    {
        return get_class($this) === __CLASS__;
    }
}
