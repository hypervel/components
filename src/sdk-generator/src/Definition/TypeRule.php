<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class TypeRule
{
    /**
     * Retain one exact mapping and its source qualification.
     *
     * @param 'extension'|'format'|'pointer'|'schema' $kind
     */
    public function __construct(
        public string $kind,
        public string $selector,
        public string|ExternalTypeMapping $type,
        public ?string $source = null,
        public ?string $file = null,
        public ?SourceNode $value = null,
    ) {
    }

    /**
     * Match a reachable schema without following references or reading files.
     */
    public function matches(SourceTarget $schema, ?string $name, string $entry): bool
    {
        if ($this->source !== null && $this->source !== $schema->node->location->source) {
            return false;
        }

        return match ($this->kind) {
            'pointer' => $schema->address->file === ($this->file ?? $entry)
                && $schema->address->pointer === $this->selector,
            'schema' => $name === $this->selector,
            'format' => $schema->node->get('format')?->value === $this->selector,
            'extension' => $this->value !== null
                && ($schema->node->get($this->selector)?->equals($this->value) ?? false),
        };
    }

    /**
     * Compare category, document and source specificity in that order.
     *
     * @return array{int, bool, bool}
     */
    public function priority(): array
    {
        return [
            match ($this->kind) {
                'pointer' => 3,
                'schema' => 2,
                'extension' => 1,
                'format' => 0,
            },
            $this->file !== null,
            $this->source !== null,
        ];
    }

    /**
     * Describe the configured target in an ambiguity or stale-rule error.
     */
    public function describe(): string
    {
        $description = "{$this->kind} [{$this->selector}]";

        if ($this->value !== null) {
            $description .= ' = ' . $this->value->describe();
        }

        if ($this->file !== null) {
            $description .= " in file [{$this->file}]";
        }

        if ($this->source !== null) {
            $description .= " for source [{$this->source}]";
        }

        return $description;
    }
}
