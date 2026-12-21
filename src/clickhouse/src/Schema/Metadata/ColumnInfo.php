<?php

declare(strict_types=1);

namespace Hypervel\ClickHouse\Schema\Metadata;

use Hypervel\ClickHouse\Types\Type;
use Hypervel\Contracts\Container\Transient;

readonly class ColumnInfo implements Transient
{
    /**
     * Retain the native column declaration and its optional expressions.
     */
    public function __construct(
        public string $name,
        public Type $type,
        public string $defaultKind,
        public string $defaultExpression,
        public string $comment,
        public string $codec,
        public string $ttl,
    ) {
    }
}
