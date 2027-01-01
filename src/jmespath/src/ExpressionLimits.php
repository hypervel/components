<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use InvalidArgumentException;

final readonly class ExpressionLimits
{
    public const int DEFAULT_BYTES = 16_384;

    public const int DEFAULT_NODES = 512;

    public const int DEFAULT_DEPTH = 32;

    /**
     * Create the compile-time limits for an expression.
     */
    public function __construct(
        public int $bytes = self::DEFAULT_BYTES,
        public int $nodes = self::DEFAULT_NODES,
        public int $depth = self::DEFAULT_DEPTH,
    ) {
        if ($bytes < 1 || $nodes < 1 || $depth < 1) {
            throw new InvalidArgumentException('Each expression limit must be at least 1.');
        }
    }
}
