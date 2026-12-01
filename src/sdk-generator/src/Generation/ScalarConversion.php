<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;

readonly class ScalarConversion
{
    /**
     * Keep one conversion's PHP type, accepted wire kinds and source for generated dispatch.
     *
     * @param null|list<string> $kinds
     * @param null|'date'|'date-time' $format
     */
    public function __construct(
        public SchemaNode $node,
        public ScalarConversionKind $kind,
        public ?array $kinds,
        public PhpType $type,
        public ?string $format = null,
    ) {
    }
}
