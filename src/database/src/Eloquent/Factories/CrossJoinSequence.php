<?php

declare(strict_types=1);

namespace Hypervel\Database\Eloquent\Factories;

use Hypervel\Support\Arr;

use function array_map;
use function array_replace;

class CrossJoinSequence extends Sequence
{
    /**
     * Create a new cross join sequence instance.
     *
     * @param array<int, array<array-key, mixed>> ...$sequences
     */
    public function __construct(array ...$sequences)
    {
        $crossJoined = array_map(
            static fn (array $states): array => array_replace([], ...$states),
            Arr::crossJoin(...$sequences),
        );

        parent::__construct(...$crossJoined);
    }
}
