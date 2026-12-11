<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Client;

use Hypervel\Contracts\Container\Transient;

/**
 * @phpstan-import-type ResolvedBinding from RequestCompiler
 */
readonly class Request implements Transient
{
    /**
     * Capture compiled SQL and resolved values without retaining caller-owned inputs.
     *
     * @param array<string, string> $parameters
     * @param list<ResolvedBinding> $resolvedBindings
     */
    public function __construct(
        public string $sql,
        public string $originalSql,
        public array $parameters = [],
        public array $resolvedBindings = [],
    ) {
    }
}
