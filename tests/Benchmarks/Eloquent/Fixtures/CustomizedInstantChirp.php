<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

/**
 * A chirp with its own version of every step a save may skip, and of one check
 * every attribute shortcut skips, so its saves and its attributes run them all.
 */
class CustomizedInstantChirp extends InstantChirp
{
    /**
     * Determine whether an attribute should be cast to a native type.
     */
    public function hasCast(string $key, array|string|null $types = null): bool
    {
        return parent::hasCast($key, $types);
    }

    /**
     * Get the attributes that have been changed since the last sync.
     */
    public function getDirty(): array
    {
        return parent::getDirty();
    }

    /**
     * Get the attributes that have been changed since the last sync for an update operation.
     */
    protected function getDirtyForUpdate(): array
    {
        return parent::getDirtyForUpdate();
    }

    /**
     * Sync the changed attributes.
     */
    public function syncChanges(): static
    {
        return parent::syncChanges();
    }

    /**
     * Convert a DateTime to a storable string.
     */
    public function fromDateTime(mixed $value): ?string
    {
        return parent::fromDateTime($value);
    }

    /**
     * Touch the owning relations of the model.
     */
    public function touchOwners(): void
    {
        parent::touchOwners();
    }
}
