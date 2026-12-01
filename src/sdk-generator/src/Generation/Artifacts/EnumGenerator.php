<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\Generation\NameResolver;
use Hypervel\SdkGenerator\OpenApi\Model\EnumShape;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Hypervel\SdkGenerator\Rendering\Description;
use Nette\PhpGenerator\Helpers;
use Nette\PhpGenerator\PhpNamespace;

class EnumGenerator
{
    /**
     * Share the generation's naming policy for enum cases.
     */
    public function __construct(private readonly NameResolver $names)
    {
    }

    /**
     * Render backed cases without generating classes for scalar or null-only enums.
     */
    public function generate(
        string $className,
        string $path,
        EnumShape $shape,
        SourceTarget $source,
        ?string $description = null,
        bool $deprecated = false,
    ): ?GeneratedType {
        if ($shape->backingType === null) {
            return null;
        }

        $namespace = new PhpNamespace(Helpers::extractNamespace($className));
        $type = $namespace->addEnum(Helpers::extractShortName($className))->setType($shape->backingType);

        if (($description = Description::normalize($description)) !== null) {
            $type->addComment($description);
        }

        if ($deprecated) {
            $type->addComment('@deprecated');
        }

        $cases = [];

        foreach ($shape->values as $member) {
            $value = $shape->backingType === 'int' ? (int) $member->value : $member->value;
            $name = $this->names->resolve((string) $value, NameKind::EnumCase, $member);

            if (isset($cases[$name])) {
                throw new GenerationException("Enum case [{$className}::{$name}] collides at [{$cases[$name]}] and [{$member->location}]. Resolve it with the naming callback.");
            }

            $cases[$name] = $member->location;
            $type->addCase($name, $value);
        }

        return new GeneratedType(ArtifactKind::Enum, $className, $path, $namespace, $type, $source->node, schemaId: $source->address->key());
    }
}
