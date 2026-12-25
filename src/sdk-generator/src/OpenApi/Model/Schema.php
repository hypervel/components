<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Closure;
use Hypervel\SdkGenerator\OpenApi\SourceKind;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

use function array_any;
use function count;
use function in_array;
use function is_bool;

readonly class Schema
{
    /**
     * Retain local schema facts without expanding referenced or recursive children.
     *
     * @param null|non-empty-list<string> $types
     * @param array<array-key, SourceTarget> $properties
     * @param list<string> $required
     * @param list<SourceTarget> $prefixItems
     * @param array<string, non-empty-list<SourceTarget>> $composition
     * @param array<string, SourceTarget> $structuralKeywords
     * @param null|non-empty-list<SourceNode> $enum
     */
    public function __construct(
        public SourceTarget $rawSource,
        public ?array $types = null,
        public bool $never = false,
        public ?SourceTarget $reference = null,
        public array $properties = [],
        public array $required = [],
        public bool|SourceTarget $items = true,
        public array $prefixItems = [],
        public bool|SourceTarget $additionalProperties = true,
        public array $composition = [],
        public array $structuralKeywords = [],
        public ?array $enum = null,
        public ?SourceNode $extensibleEnum = null,
        public ?string $format = null,
        public ?string $title = null,
        public ?string $description = null,
        public bool $readOnly = false,
        public bool $writeOnly = false,
        public bool $deprecated = false,
        public ?SourceNode $default = null,
        public ?SourceNode $constant = null,
        public ?SourceTarget $discriminator = null,
    ) {
    }

    /**
     * Return mandatory composition members without discarding their original groups.
     *
     * @return list<SourceTarget>
     */
    public function conjunctionMembers(): array
    {
        $members = $this->composition['allOf'] ?? [];

        foreach (['anyOf', 'oneOf'] as $kind) {
            if (count($this->composition[$kind] ?? []) === 1) {
                $members[] = $this->composition[$kind][0];
            }
        }

        return $members;
    }

    /**
     * Identify conversion requirements apart from references and composition.
     *
     * @param Closure(bool|SourceTarget): bool $isUnconstrained
     */
    public function hasLocalConstraints(Closure $isUnconstrained): bool
    {
        return $this->required !== [] || $this->hasValueConstraints($isUnconstrained);
    }

    /**
     * Distinguish value conversion from presence requirements on an enclosing object.
     *
     * @param Closure(bool|SourceTarget): bool $isUnconstrained
     * @param array<array-key, true> $declaredProperties properties already owned by an enclosing object
     */
    public function hasValueConstraints(Closure $isUnconstrained, array $declaredProperties = []): bool
    {
        return $this->types !== null
            || $this->never
            || array_any($this->properties, static fn (SourceTarget $property, string|int $name): bool => ! isset($declaredProperties[$name]) || ! $isUnconstrained($property))
            || ! $isUnconstrained($this->additionalProperties)
            || ! $isUnconstrained($this->items)
            || $this->prefixItems !== []
            || $this->structuralKeywords !== []
            || $this->enum !== null
            || ($this->constant !== null && ! in_array($this->constant->kind, [SourceKind::Object, SourceKind::Array], true))
            || $this->extensibleEnum !== null
            || $this->format !== null
            || $this->discriminator !== null;
    }

    /**
     * Read a literal constraint without discarding its source target.
     */
    public static function booleanValue(bool|SourceTarget $constraint): ?bool
    {
        return is_bool($constraint)
            ? $constraint
            : ($constraint->node->kind === SourceKind::Boolean ? $constraint->node->boolean() : null);
    }
}
