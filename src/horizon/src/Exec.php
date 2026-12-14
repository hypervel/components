<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use function exec;

class Exec
{
    /**
     * Run the given command.
     *
     * @return list<string>
     */
    public function run(string $command): array
    {
        exec($command, $output);

        return $output;
    }
}
