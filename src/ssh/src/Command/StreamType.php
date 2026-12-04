<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Command;

enum StreamType: string
{
    case Stdout = 'out';
    case Stderr = 'err';
}
