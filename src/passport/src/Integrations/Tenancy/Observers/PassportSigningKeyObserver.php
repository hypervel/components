<?php

declare(strict_types=1);

namespace Hypervel\Passport\Integrations\Tenancy\Observers;

use Hypervel\Passport\SigningKey;
use Hypervel\Support\Str;
use Hypervel\Tenancy\TenantSettings;

class PassportSigningKeyObserver
{
    /**
     * Create the key-set revision observer.
     */
    public function __construct(protected TenantSettings $settings)
    {
    }

    /**
     * Change the server identifier within the key creation transaction.
     */
    public function created(SigningKey $key): void
    {
        $this->publishRevision($key);
    }

    /**
     * Change the server identifier when a key is explicitly revoked.
     */
    public function deleted(SigningKey $key): void
    {
        $this->publishRevision($key);
    }

    /**
     * Update the owning tenant without overwriting its other settings.
     */
    protected function publishRevision(SigningKey $key): void
    {
        // Repository mutations wrap the key and this revision in one transaction.
        // Retention updates and pruning use query writes and need no new revision.
        $this->settings->set($key->getAttribute('tenant_id'), 'passport.keys_version', (string) Str::uuid7());
    }
}
