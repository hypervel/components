<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\OpenApi\Model\SchemaNode;
use Hypervel\SdkGenerator\OpenApi\Model\SchemaUse;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\Rendering\SchemaDocumentation;

readonly class SchemaClass
{
    /**
     * Retain one shared declaration and its independently compiled input and output uses.
     *
     * @param array<string, SourceNode> $extensions
     * @param array<array-key, string> $properties
     */
    public function __construct(
        public ArtifactKind $kind,
        public string $className,
        public string $path,
        public SchemaNode $node,
        public SourceTarget $primary,
        public ?SchemaUse $input,
        public ?SchemaUse $output,
        public SchemaDocumentation $documentation,
        public array $extensions,
        public array $properties,
    ) {
    }

    /**
     * Identify values that need a backed enum or concrete data declaration.
     */
    public static function kindFor(SchemaNode $node): ?ArtifactKind
    {
        return match (true) {
            $node->enum?->backingType !== null => ArtifactKind::Enum,
            $node->object !== null && ($node->object->properties !== [] || $node->object->additionalProperties === false) => ArtifactKind::Data,
            default => null,
        };
    }
}
