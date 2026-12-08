<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Engine\Http\V2;

interface ClientFactoryInterface
{
    /**
     * Create an HTTP/2 client.
     *
     * @param array<string, mixed> $settings
     */
    public function make(
        string $host,
        int $port = 80,
        bool $ssl = false,
        array $settings = [],
    ): ClientInterface;
}
