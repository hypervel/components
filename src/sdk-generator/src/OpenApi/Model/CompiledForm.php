<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Generator;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class CompiledForm
{
    /**
     * Retain named inputs, bag membership and field codecs independently of the source version.
     *
     * @param array<array-key, FormField> $fields
     * @param list<string> $required
     * @param array<array-key, SourceTarget> $declarations
     * @param list<string> $excluded
     * @param list<string> $warnings
     * @param list<PresenceGroup> $presenceGroups
     */
    public function __construct(
        public array $fields,
        public array $required,
        public ?FormField $additionalFields,
        public array $declarations,
        public array $excluded = [],
        public array $warnings = [],
        public array $presenceGroups = [],
        public ?Schema $primary = null,
    ) {
    }

    /**
     * Queue converted values while leaving raw carriers under body ownership.
     *
     * @return Generator<int, SchemaUse>
     */
    public function schemaUses(): Generator
    {
        foreach ($this->fields as $field) {
            if ($field->codec !== ValueCodec::Raw && $field->schema !== null) {
                yield $field->schema;
            }
        }

        if ($this->additionalFields?->codec !== ValueCodec::Raw && $this->additionalFields?->schema !== null) {
            yield $this->additionalFields->schema;
        }
    }
}
