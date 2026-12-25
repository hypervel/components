<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Engine\Http;

use SensitiveParameter;

interface ClientInterface
{
    /**
     * Configure the client.
     *
     * @param array<string, mixed> $settings
     */
    public function set(array $settings): void;

    /**
     * Send an HTTP request.
     *
     * @param array<string, string|string[]> $headers supply one value per field, except Cookie, which accepts multiple values
     */
    public function request(string $method = 'GET', string $path = '/', #[SensitiveParameter] array $headers = [], string $contents = '', string $version = '1.1'): RawResponseInterface;

    /**
     * Return the statistics from the last transfer.
     *
     * @return array<string, scalar>
     */
    public function getStats(): array;

    /**
     * Determine if the client has a connected socket.
     */
    public function isConnected(): bool;

    /**
     * Close the connection.
     */
    public function close(): void;
}
