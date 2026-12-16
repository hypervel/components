<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Hypervel\Support\CoroutineCleanup;
use League\Flysystem\Ftp\FtpAdapter as FlysystemFtpAdapter;

/**
 * @internal
 */
class FtpAdapter extends FlysystemFtpAdapter
{
    /**
     * Close the Swoole FTP connection even when Flysystem destroys the adapter outside a coroutine.
     */
    public function disconnect(): void
    {
        CoroutineCleanup::run(parent::disconnect(...));
    }
}
