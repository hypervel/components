<?php

declare(strict_types=1);

namespace Hypervel\Ssh\Auth;

use SensitiveParameter;
use SensitiveParameterValue;

use function hash;

class PasswordCredential extends Credential
{
    protected SensitiveParameterValue $password;

    public function __construct(#[SensitiveParameter] string $password)
    {
        $this->password = new SensitiveParameterValue($password);
    }

    /**
     * Get the password.
     */
    public function password(): string
    {
        return (string) $this->password->getValue();
    }

    /**
     * Get a stable, non-secret fingerprint for pool identity.
     */
    public function fingerprintForPooling(): string
    {
        return hash('sha256', 'password|' . hash('sha256', $this->password()));
    }
}
