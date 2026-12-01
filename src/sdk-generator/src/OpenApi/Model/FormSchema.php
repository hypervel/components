<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class FormSchema
{
    /**
     * Retain source-owned form membership and the encodings of its input fields.
     *
     * @param array<array-key, Encoding> $encodings
     * @param array<array-key, SourceTarget> $declarations
     * @param list<PresenceGroup> $presenceGroups
     */
    public function __construct(
        public ObjectShape $shape,
        public array $encodings,
        public Schema $primary,
        public array $declarations,
        public array $presenceGroups = [],
    ) {
    }
}
