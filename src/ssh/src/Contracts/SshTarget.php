<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Contracts;

use Hypervel\Ssh\Auth\Credential;
use Hypervel\Ssh\HostKey\HostKeyFingerprint;

interface SshTarget
{
    /**
     * Get the SSH host.
     */
    public function sshHost(): string;

    /**
     * Get the SSH port.
     */
    public function sshPort(): int;

    /**
     * Get the SSH username.
     */
    public function sshUsername(): ?string;

    /**
     * Get the SSH credential.
     */
    public function sshCredential(): ?Credential;

    /**
     * Get the pinned host-key fingerprint.
     */
    public function sshHostKeyFingerprint(): ?HostKeyFingerprint;
}
