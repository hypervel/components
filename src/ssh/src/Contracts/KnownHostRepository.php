<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Contracts;

use Hypervel\Ssh\HostKey\HostKeyFingerprint;

interface KnownHostRepository
{
    /**
     * Find the stored host-key fingerprint for a target.
     */
    public function find(SshTarget $target): ?HostKeyFingerprint;

    /**
     * Store the host-key fingerprint for a target.
     *
     * Implementations must treat storing the same fingerprint concurrently as
     * idempotent and must treat a different already-stored fingerprint as a
     * conflict unless the app has explicitly chosen a rotation workflow.
     */
    public function store(SshTarget $target, HostKeyFingerprint $fingerprint): void;

    /**
     * Forget the stored host-key fingerprint for a target.
     */
    public function forget(SshTarget $target): void;
}
