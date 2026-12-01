<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Generator;

readonly class CompiledRequestBody
{
    /**
     * Retain body presence, selected media and the values that require wire conversion.
     */
    public function __construct(
        public RequestBody $source,
        public MediaSelection $media,
        public BodyEncoder $encoder,
        public ?SchemaUse $schema = null,
        public ?CompiledForm $form = null,
    ) {
    }

    /**
     * Supply only schema-converted inputs to the reachable graph.
     *
     * @return Generator<int, SchemaUse>
     */
    public function schemaUses(): Generator
    {
        if ($this->schema !== null) {
            yield $this->schema;
        }

        if ($this->form !== null) {
            yield from $this->form->schemaUses();
        }
    }
}
