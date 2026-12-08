<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Options;

use Closure;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;

readonly class ConversionOptions
{
    /**
     * Configure native mapping representation, limits and postorder transformation.
     *
     * @param null|Closure(mixed, mixed, list<int|string>): mixed $reviver
     */
    public function __construct(
        public int $maxAliasCount = 100,
        public int $maxDepth = Yaml::DEFAULT_MAX_DEPTH,
        public ?Closure $reviver = null,
        public bool $associative = true,
    ) {
        if ($maxAliasCount < -1) {
            throw new InvalidArgumentException('The maximum alias count must be at least minus one.');
        }

        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum conversion depth must be at least one.');
        }
    }
}
