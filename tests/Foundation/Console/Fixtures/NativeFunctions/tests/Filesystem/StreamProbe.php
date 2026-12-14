<?php

declare(strict_types=1);

namespace Example\Tests\Filesystem;

class StreamProbe
{
    /**
     * Return code that replaces native functions in a child process.
     *
     * @return list<string>
     */
    public function code(): array
    {
        return [
            <<<'CODE'
namespace Example\Filesystem {
    function fopen(string $filename, string $mode): false
    {
        return false;
    }
}
CODE,
            'namespace Example\Filesystem; function &rename(string $from, string $to): bool { return false; }',
        ];
    }
}
