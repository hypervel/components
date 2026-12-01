<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\Definition\TypeRule;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class SchemaComposition
{
    /**
     * Retain effective root kinds and only the structural branches still owned by generation.
     *
     * @param null|list<string> $types
     * @param list<Schema> $branches
     * @param list<array{source: SourceTarget, rule: TypeRule}> $mapped
     * @param list<SchemaGroup> $groups
     * @param list<SchemaGroup> $consumedGroups
     * @param list<PresenceGroup> $presenceGroups
     */
    public function __construct(
        public SchemaUse $use,
        public ?array $types,
        public array $branches,
        public array $mapped,
        public array $groups = [],
        public array $consumedGroups = [],
        public ?SourceTarget $primary = null,
        public array $presenceGroups = [],
    ) {
    }

    /**
     * Retain unconditional presence inferred from otherwise conditional groups.
     *
     * @return array<array-key, SourcePointer>
     */
    public function presenceRequired(): array
    {
        $required = [];

        foreach ($this->presenceGroups as $group) {
            $required += $group->required();
        }

        return $required;
    }
}
