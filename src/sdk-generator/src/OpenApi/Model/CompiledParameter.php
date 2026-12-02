<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

readonly class CompiledParameter
{
    /**
     * Retain the wire encoder and only the schema used for generated value conversion.
     */
    public function __construct(
        public Parameter $source,
        public ValueCodec $codec,
        public ?SchemaUse $schema,
    ) {
    }
}
