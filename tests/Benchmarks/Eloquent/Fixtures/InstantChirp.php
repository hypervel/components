<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

use Hypervel\Database\Eloquent\Model;
use UnitEnum;

/**
 * A chirp whose connection answers every statement at once, for the scenarios that write.
 */
class InstantChirp extends Model
{
    protected UnitEnum|string|null $connection = 'instant';

    protected ?string $table = 'chirps';

    protected array $fillable = ['text', 'author_id'];
}
