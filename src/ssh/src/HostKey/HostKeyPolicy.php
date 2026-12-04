<?php

declare(strict_types=1);

namespace Hypervel\Ssh\HostKey;

enum HostKeyPolicy: string
{
    case Strict = 'strict';
    case AcceptNew = 'accept-new';
    case None = 'none';
}
