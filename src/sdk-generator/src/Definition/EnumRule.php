<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class EnumRule
{
    /**
     * Retain one named or pointer-qualified enum representation policy.
     *
     * @param 'pointer'|'schema' $kind
     */
    public function __construct(
        public string $kind,
        public string $selector,
        public EnumMode $mode,
        public ?string $source = null,
        public ?string $file = null,
    ) {
    }

    /**
     * Match the original component name or current source address.
     */
    public function matches(SourceTarget $schema, ?string $name, string $entry): bool
    {
        if ($this->source !== null && $this->source !== $schema->node->location->source) {
            return false;
        }

        return $this->kind === 'schema'
            ? $name === $this->selector
            : $schema->address->file === ($this->file ?? $entry) && $schema->address->pointer === $this->selector;
    }

    /**
     * Prefer pointers, explicit files and then source-qualified registrations.
     *
     * @return array{bool, bool, bool}
     */
    public function priority(): array
    {
        return [$this->kind === 'pointer', $this->file !== null, $this->source !== null];
    }

    /**
     * Describe the policy in stale-target and compatibility errors.
     */
    public function describe(): string
    {
        $description = $this->kind === 'schema' ? "enum [{$this->selector}]" : "enum pointer [{$this->selector}]";

        if ($this->file !== null) {
            $description .= " in file [{$this->file}]";
        }

        if ($this->source !== null) {
            $description .= " for source [{$this->source}]";
        }

        return $description;
    }
}
