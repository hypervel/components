<?php

declare(strict_types=1);

namespace Hypervel\Ssh\HostKey;

use Hypervel\Ssh\Algorithms\HostKeyType;
use Hypervel\Ssh\Exceptions\ConnectionException;

class HostKeyMismatchException extends ConnectionException
{
    public function __construct(
        protected string $host,
        protected int $port,
        protected ?string $username,
        protected HostKeyFingerprint $expected,
        protected HostKeyFingerprint $actual,
        protected ?HostKeyType $keyType = null,
    ) {
        parent::__construct("The SSH host key for [{$host}:{$port}] does not match the stored fingerprint.");
    }

    /**
     * Get the SSH host.
     */
    public function host(): string
    {
        return $this->host;
    }

    /**
     * Get the SSH port.
     */
    public function port(): int
    {
        return $this->port;
    }

    /**
     * Get the SSH username.
     */
    public function username(): ?string
    {
        return $this->username;
    }

    /**
     * Get the expected host-key fingerprint.
     */
    public function expected(): HostKeyFingerprint
    {
        return $this->expected;
    }

    /**
     * Get the actual host-key fingerprint.
     */
    public function actual(): HostKeyFingerprint
    {
        return $this->actual;
    }

    /**
     * Get the negotiated host-key type.
     */
    public function keyType(): ?HostKeyType
    {
        return $this->keyType;
    }
}
