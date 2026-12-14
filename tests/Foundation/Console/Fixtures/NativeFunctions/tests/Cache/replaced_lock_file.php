<?php

declare(strict_types=1);

namespace Example\Filesystem {
    function flock(mixed $stream, int $operation): bool
    {
        // A replacement may delegate to the native function.
        return \flock($stream, $operation);
    }
}

namespace {
    if (! function_exists('unlink')) {
        function unlink(string $filename): bool
        {
            return true;
        }
    }
}
