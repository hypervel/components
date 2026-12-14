<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Engine\Http;

interface ClientInterface
{
    /**
     * Configure the client.
     *
     * @param array<string, mixed> $settings
     */
    public function set(array $settings): bool;

    /**
     * Send an HTTP request.
     *
     * @param array<string, string|string[]> $headers
     */
    public function request(string $method = 'GET', string $path = '/', array $headers = [], string $contents = '', string $version = '1.1'): RawResponseInterface;
}
