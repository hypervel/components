<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

/**
 * A chirp with default values worked out per instance, so every instance runs the constructor's own steps.
 */
class DefaultedChirp extends Chirp
{
    protected ?string $table = 'chirps';

    /**
     * Get the default attribute values for the model.
     */
    protected function defaults(): array
    {
        return ['text' => ''];
    }
}
