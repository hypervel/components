<?php

declare(strict_types=1);

namespace Hypervel\Database\Console;

use InvalidArgumentException;
use Symfony\Component\Console\Input\InputInterface;

use function is_string;
use function trim;

/** @internal */
final class DatabaseOption
{
    public static function read(InputInterface $input): ?string
    {
        $database = $input->getOption('database');
        if ($database === null && ! $input->hasParameterOption('--database', true)) {
            return null;
        }

        if (! is_string($database) || trim($database) === '') {
            throw new InvalidArgumentException('Supply a connection name for --database or omit the option.');
        }

        return $database;
    }
}
