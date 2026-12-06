<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Auth;

use function hash;

class AgentCredential extends Credential
{
    /**
     * Get a stable, non-secret fingerprint for pool identity.
     */
    public function fingerprintForPooling(): string
    {
        return hash('sha256', 'agent|process');
    }
}
