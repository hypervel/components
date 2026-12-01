<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\Model\SdkModel;

readonly class GenerationContext
{
    /**
     * Share the resolved model and naming and type policies across artifact generators.
     */
    public function __construct(
        public SdkModel $model,
        public NameResolver $names,
        public SchemaClassRegistry $classes,
        public PhpTypeResolver $types,
    ) {
    }

    /**
     * Read an effective value from its source's compiled graph.
     */
    public function schema(SchemaUse $use): SchemaNode
    {
        return $this->model->sources[$use->source->node->location->source]->schemas[$use->key()];
    }

    /**
     * Resolve scalar conversions against the same enum declarations used in PHP signatures.
     *
     * @return list<ScalarConversion>
     */
    public function scalarConversions(SchemaUse $use): array
    {
        return $this->types->scalarConversions($use);
    }
}
