<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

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
    }
}
