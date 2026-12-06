<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support\Concerns;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Support\Str;

use function is_string;
use function strtolower;

trait ValidatesAuthenticatableIdentifiers
{
    /**
     * Return a canonical UUID identifier for an authenticatable.
     */
    protected function canonicalIdentifier(
        ?Authenticatable $user,
    ): ?string {
        if ($user === null) {
            return null;
        }

        $identifier = $user->getAuthIdentifier();

        return is_string($identifier)
            && $this->isCanonicalIdentifier($identifier)
                ? $identifier
                : null;
    }

    /**
     * Determine whether an identifier is a lowercase UUID of any version.
     */
    protected function isCanonicalIdentifier(string $identifier): bool
    {
        return $identifier === strtolower($identifier)
            && Str::isUuid($identifier);
    }
}
