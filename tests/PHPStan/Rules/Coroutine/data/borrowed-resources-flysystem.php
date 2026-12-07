<?php

declare(strict_types=1);

namespace Hypervel\Tests\PHPStan\Rules\Coroutine\BorrowedResourcesFlysystem;

use Hypervel\Filesystem\Contracts\FlysystemFilesystem;
use Hypervel\Filesystem\FilesystemAdapter;
use League\Flysystem\FilesystemOperator;

class FlysystemEscapes
{
    public function returns(FlysystemFilesystem $disk, FilesystemAdapter $local): void
    {
        $disk->withDriver(fn (FilesystemOperator $driver) => $driver);
        $local->withDriver(fn (FilesystemOperator $driver) => $driver);
    }
}
