<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;

class UnsupportedTransportException extends InvalidArgumentException implements GuzzleException
{
    /**
     * Identify the unsupported feature without exposing request values.
     */
    public function __construct(string $feature)
    {
        parent::__construct("The Swoole HTTP transport does not support [{$feature}]. Use transport(HttpTransport::Curl) instead.");
    }
}
