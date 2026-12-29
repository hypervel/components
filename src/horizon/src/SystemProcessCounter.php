<?php

declare(strict_types=1);

namespace Hypervel\Horizon;

use RuntimeException;
use Symfony\Component\Process\Process;

use function preg_last_error_msg;
use function preg_match_all;
use function preg_quote;

class SystemProcessCounter
{
    /**
     * The default base command.
     */
    protected const string DEFAULT_COMMAND = 'horizon:work';

    /**
     * The base command to search for.
     */
    public static string $command = self::DEFAULT_COMMAND;

    /**
     * Get the number of Horizon workers for a given supervisor.
     */
    public function get(string $name): int
    {
        $process = Process::fromShellCommandline('exec ps aux | grep ' . static::$command, null, ['COLUMNS' => '2000']);

        $process->run();

        $count = preg_match_all('/ --supervisor=' . preg_quote($name, '/') . '(?= --|$)/m', $process->getOutput());

        return $count === false ? throw new RuntimeException(preg_last_error_msg()) : $count;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$command = self::DEFAULT_COMMAND;
    }
}
