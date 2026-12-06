<?php

declare(strict_types=1);

namespace Example\Support;

// A closure in the constructor arguments does not turn the class's methods into functions.
$counter = new class(function (): void {}) {
    public function __construct(callable $callback)
    {
    }

    public function count(): int
    {
        return 0;
    }
};

class Setup
{
    public function describe(string $value): string
    {
        // The last brace is string content, so it does not close this method.
        return "{$value}}";
    }

    public function count(): int
    {
        return 0;
    }

    public function boot(): void
    {
        // PHP declares Example\Support\unlink() when this method runs.
        function unlink(string $filename): bool
        {
            return true;
        }
    }
}
