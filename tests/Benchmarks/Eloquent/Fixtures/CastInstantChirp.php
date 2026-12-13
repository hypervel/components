<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

/**
 * An instant chirp with the common casts, and one cast that takes the general checks.
 */
class CastInstantChirp extends InstantChirp
{
    protected array $fillable = ['text', 'author_id', 'pinned', 'published_at', 'tags', 'rating'];

    protected array $casts = [
        'author_id' => 'int',
        'pinned' => 'bool',
        'published_at' => 'datetime',
        'tags' => 'array',
        'rating' => 'decimal:2',
    ];
}
