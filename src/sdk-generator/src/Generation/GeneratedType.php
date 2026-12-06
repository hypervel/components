<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation;

use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Nette\PhpGenerator\ClassLike;
use Nette\PhpGenerator\PhpNamespace;

use function in_array;
use function strcasecmp;

readonly class GeneratedType
{
    /**
     * Keep artifact identity fixed while exposing its structured PHP for customization.
     *
     * @param list<string> $methodOverrides
     * @param list<string> $propertyOverrides
     */
    public function __construct(
        private ArtifactKind $kind,
        private string $className,
        private string $path,
        private PhpNamespace $namespace,
        private ClassLike $type,
        private SourceNode $source,
        private ?string $operationId = null,
        private ?string $schemaId = null,
        private ?string $variant = null,
        private array $methodOverrides = [],
        private array $propertyOverrides = [],
    ) {
    }

    /**
     * Return the artifact's role in the SDK.
     */
    public function kind(): ArtifactKind
    {
        return $this->kind;
    }

    /**
     * Return the fully qualified PHP name assigned during naming.
     */
    public function className(): string
    {
        return $this->className;
    }

    /**
     * Return the artifact's path relative to generated output.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Return the PHP namespace and its editable imports.
     */
    public function namespace(): PhpNamespace
    {
        return $this->namespace;
    }

    /**
     * Return the editable class, interface, trait or enum definition.
     */
    public function type(): ClassLike
    {
        return $this->type;
    }

    /**
     * Return the immutable provider source for this artifact.
     */
    public function source(): SourceNode
    {
        return $this->source;
    }

    /**
     * Return the original operation identifier when this artifact belongs to one.
     */
    public function operationId(): ?string
    {
        return $this->operationId;
    }

    /**
     * Return the resolved schema identity when this artifact belongs to one.
     */
    public function schemaId(): ?string
    {
        return $this->schemaId;
    }

    /**
     * Return the configured operation variant name.
     */
    public function variant(): ?string
    {
        return $this->variant;
    }

    /**
     * Determine whether the generator deliberately overrides an inherited method.
     */
    public function overridesMethod(string $name): bool
    {
        foreach ($this->methodOverrides as $override) {
            if (strcasecmp($override, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the generator deliberately overrides an inherited property.
     */
    public function overridesProperty(string $name): bool
    {
        return in_array($name, $this->propertyOverrides, true);
    }
}
