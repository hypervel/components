<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

use Hypervel\Database\Eloquent\Concerns\HasUuids;

/**
 * The same chirp with a UUID key, whose type and incrementing getters come from the trait.
 */
class UuidInstantChirp extends CastInstantChirp
{
    use HasUuids;
}
