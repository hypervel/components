<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use function strtr;

readonly class SourcePointer
{
    /**
     * Identify a value in an original source document.
     */
    public function __construct(
        public string $definition,
        public string $source,
        public string $file,
        public string $pointer = '',
    ) {
    }

    /**
     * Locate a child using a literal property name or array index.
     */
    public function child(int|string $key): self
    {
        return new self(
            $this->definition,
            $this->source,
            $this->file,
            $this->pointer . '/' . strtr((string) $key, ['~' => '~0', '/' => '~1']),
        );
    }

    /**
     * Describe the source location and its owning SDK definition.
     */
    public function __toString(): string
    {
        return "{$this->file}#{$this->pointer} (source: {$this->source}, definition: {$this->definition})";
    }
}
