<?php

declare(strict_types=1);

namespace Example\Support;

use Countable;

use function Example\Other\{rename, unlink};
use function strlen;

class Helpers implements Countable
{
    public function count(): int
    {
        $stream = new class {
            public function fopen(): string
            {
                return 'stream';
            }
        };

        return strlen((fn (): string => $stream->fopen())());
    }
}

function local_helper(string $value): callable
{
    return function () use ($value): string {
        return $value;
    };
}
