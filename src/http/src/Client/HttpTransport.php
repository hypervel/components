<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

enum HttpTransport: string
{
    case Curl = 'curl';
    case Swoole = 'swoole';
}
