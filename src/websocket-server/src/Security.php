<?php

declare(strict_types=1);

namespace Hypervel\WebSocketServer;

use function base64_decode;
use function base64_encode;
use function preg_match;
use function sha1;
use function strlen;
use function trim;

class Security
{
    public const string VERSION = '13';

    public const string PATTERN = '#^[+/0-9A-Za-z]{21}[AQgw]==$#';

    public const string KEY = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    public const string SEC_WEBSOCKET_KEY = 'sec-websocket-key';

    public const string SEC_WEBSOCKET_VERSION = 'sec-websocket-version';

    public const string SEC_WEBSOCKET_PROTOCOL = 'sec-websocket-protocol';

    /**
     * Determine if the given key is an invalid WebSocket security key.
     */
    public function isInvalidSecurityKey(string $key): bool
    {
        return preg_match(self::PATTERN, $key) === 0 || strlen(base64_decode($key)) !== 16;
    }

    /**
     * Get the headers for the WebSocket handshake response.
     *
     * @return array<string, string>
     */
    public function handshakeHeaders(string $key): array
    {
        return [
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Accept' => $this->sign($key),
            'Sec-WebSocket-Version' => self::VERSION,
        ];
    }

    /**
     * Sign the WebSocket key.
     */
    public function sign(string $key): string
    {
        return base64_encode(sha1(trim($key) . self::KEY, true));
    }
}
