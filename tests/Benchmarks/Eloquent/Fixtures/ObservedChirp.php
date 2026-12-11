<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

/**
 * A chirp whose retrieved event has a listener, registered by the benchmark script.
 */
class ObservedChirp extends Chirp
{
    protected ?string $table = 'chirps';
}
