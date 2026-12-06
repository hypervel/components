<?php

declare(strict_types=1);

namespace Hypervel\Oidc\Concerns;

use Hypervel\Database\Eloquent\Model;

/**
 * @mixin Model
 * @property null|array<string, mixed> $oidc
 */
trait HasOidcContext
{
    /**
     * Preserve inherited identity context alongside the credential's own casts.
     */
    public function initializeHasOidcContext(): void
    {
        $this->mergeCasts(['oidc' => 'array']);
    }
}
