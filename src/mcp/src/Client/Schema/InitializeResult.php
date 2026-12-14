<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Client\Schema;

use Hypervel\Mcp\Enums\ProtocolVersion;
use Hypervel\Mcp\Exceptions\ClientException;
use Hypervel\Mcp\Schema\Implementation;
use Hypervel\Support\Arr;

use function array_intersect;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

class InitializeResult
{
    /**
     * Create a legacy initialization result.
     *
     * @param array<string, mixed> $capabilities
     */
    public function __construct(
        public string $protocolVersion,
        public array $capabilities,
        public Implementation $serverInfo,
        public ?string $instructions = null,
    ) {
    }

    /**
     * Parse and validate the server's initialization response.
     *
     * @param array<string, mixed> $payload
     */
    public static function from(array $payload): self
    {
        $protocolVersion = Arr::get($payload, 'protocolVersion');
        $capabilities = Arr::get($payload, 'capabilities');
        $serverInfo = Implementation::from(Arr::get($payload, 'serverInfo'));
        $instructions = Arr::get($payload, 'instructions');

        $version = is_string($protocolVersion) ? ProtocolVersion::tryFrom($protocolVersion) : null;
        $supported = array_intersect(ProtocolVersion::initializeSupported(), ProtocolVersion::clientSupported());

        if (! $version instanceof ProtocolVersion || ! in_array($version->value, $supported, true)) {
            throw new ClientException(sprintf(
                'The server chose protocol version [%s]. This client supports [%s].',
                is_string($protocolVersion) ? $protocolVersion : 'none',
                implode(', ', $supported),
            ));
        }

        if (! is_array($capabilities) || ! $serverInfo instanceof Implementation) {
            throw new ClientException('Invalid initialize response from server.');
        }

        return new self(
            protocolVersion: $protocolVersion,
            capabilities: $capabilities,
            serverInfo: $serverInfo,
            instructions: is_string($instructions) ? $instructions : null,
        );
    }
}
