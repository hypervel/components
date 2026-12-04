<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Support;

class TargetIdentity
{
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly ?string $username = null,
        public readonly ?string $group = null,
    ) {
    }

    /**
     * Convert the target identity to an array.
     *
     * @return array{host: string, port: int, username: null|string, group: null|string}
     */
    public function toArray(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'username' => $this->username,
            'group' => $this->group,
        ];
    }
}
