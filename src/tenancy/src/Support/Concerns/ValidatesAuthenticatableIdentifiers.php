<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Support\Concerns;

use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\Str;

use function Hypervel\Support\enum_value;
use function is_int;
use function is_string;
use function preg_match;
use function strtolower;

trait ValidatesAuthenticatableIdentifiers
{
    /**
     * Return a canonical identifier for an authenticatable.
     */
    protected function canonicalIdentifier(
        ?Authenticatable $user,
    ): int|string|null {
        if ($user === null) {
            return null;
        }

        return $this->normalizeIdentifier($user->getAuthIdentifier());
    }

    /**
     * Return a canonical primary key for an Eloquent model.
     */
    protected function canonicalModelKey(?Model $model): int|string|null
    {
        if ($model === null) {
            return null;
        }

        return $this->normalizeIdentifier(enum_value($model->getKey()));
    }

    /**
     * Normalize a native integer, UUID, or ULID identifier without lossy narrowing.
     */
    protected function normalizeIdentifier(mixed $identifier): int|string|null
    {
        if (is_int($identifier)) {
            return $identifier >= 0 ? $identifier : null;
        }

        if (! is_string($identifier) || $identifier === '') {
            return null;
        }

        if (preg_match('/\A(?:0|[1-9][0-9]*)\z/', $identifier) === 1) {
            return $identifier;
        }

        if ($identifier === strtolower($identifier) && (Str::isUuid($identifier) || Str::isUlid($identifier))) {
            return $identifier;
        }

        return null;
    }

    /**
     * Compare two already-normalized canonical identifiers strictly.
     */
    protected function identifiersMatch(int|string $left, int|string $right): bool
    {
        return (string) $left === (string) $right;
    }
}
