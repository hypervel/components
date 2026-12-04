<?php

declare(strict_types=1);

namespace Hypervel\Ssh;

enum SshDriver: string
{
    case Swoole = 'swoole';
}
