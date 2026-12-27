<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use Hypervel\Console\Command;
use Hypervel\Support\Arr;

abstract class DatabaseInspectionCommand extends Command
{
    /**
     * Get the connection configuration details for the given connection.
     *
     * @return array<string, mixed>
     */
    protected function getConfigFromDatabase(?string $database): array
    {
        $database ??= config()->string('database.default');

        return Arr::except(config()->array('database.connections.' . $database), ['password']);
    }
}
