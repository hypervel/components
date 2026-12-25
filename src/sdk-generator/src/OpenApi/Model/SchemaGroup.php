<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class SchemaGroup
{
    /**
     * Retain an alternative group and members already implied by its enclosing use.
     *
     * @param 'anyOf'|'oneOf' $kind
     * @param non-empty-list<SourceTarget> $members
     * @param list<SourceTarget> $implied
     */
    public function __construct(
        public Schema $schema,
        public string $kind,
        public array $members,
        public array $implied = [],
    ) {
    }
}
