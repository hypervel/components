<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Engine\Http;

use Stringable;

interface Http
{
    public const string DEFAULT_PROTOCOL_VERSION = '1.1';

    /**
     * Pack an HTTP request.
     *
     * @param array<string, string|string[]> $headers
     */
    public static function packRequest(string $method, string|Stringable $path, array $headers = [], string|Stringable $body = '', string $protocolVersion = self::DEFAULT_PROTOCOL_VERSION): string;

    /**
     * Pack an HTTP response.
     *
     * @param array<string, string|string[]> $headers
     */
    public static function packResponse(int $statusCode, string $reasonPhrase = '', array $headers = [], string|Stringable $body = '', string $protocolVersion = self::DEFAULT_PROTOCOL_VERSION): string;
}
