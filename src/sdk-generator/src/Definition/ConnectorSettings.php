<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

readonly class ConnectorSettings
{
    /**
     * Hold validated connector defaults for server resolution and rendering.
     *
     * @param array<string, list<string>|string> $headers
     * @param array<string, mixed> $query
     * @param array<string, mixed> $options
     * @param array<string, string> $serverVariables
     */
    public function __construct(
        public string $name,
        public ?string $connection,
        public array $headers,
        public array $query,
        public array $options,
        public ?string $baseUrl,
        public bool $useSourceServer,
        public ?int $serverIndex,
        public array $serverVariables,
        public ?string $origin,
        public bool $allowBaseUrlOverride,
    ) {
    }
}
