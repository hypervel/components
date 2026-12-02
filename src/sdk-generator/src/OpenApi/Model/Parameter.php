<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\MediaType;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class Parameter
{
    /**
     * Describe an effective wire parameter before schema graph resolution.
     */
    public function __construct(
        public string $name,
        public string $location,
        public bool $required,
        public ?SourceTarget $schema,
        public ?MediaType $contentType,
        public ?string $style,
        public bool $explode,
        public ?string $collectionFormat,
        public bool $allowReserved,
        public bool $allowEmptyValue,
        public ?string $description,
        public bool $deprecated,
        public SourceTarget $rawSource,
        public SourceTarget $declaration,
    ) {
    }

    /**
     * Require this input while retaining its wire contract and provenance.
     */
    public function requiringValue(): self
    {
        return new self(
            $this->name,
            $this->location,
            true,
            $this->schema,
            $this->contentType,
            $this->style,
            $this->explode,
            $this->collectionFormat,
            $this->allowReserved,
            $this->allowEmptyValue,
            $this->description,
            $this->deprecated,
            $this->rawSource,
            $this->declaration,
        );
    }
}
