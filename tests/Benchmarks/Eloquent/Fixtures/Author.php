<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\HasMany;
use UnitEnum;

class Author extends Model
{
    protected UnitEnum|string|null $connection = 'benchmark';

    /**
     * Get the chirps the author wrote.
     *
     * @return HasMany<Chirp, $this>
     */
    public function chirps(): HasMany
    {
        return $this->hasMany(Chirp::class);
    }
}
