<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class RequestBody
{
    /**
     * Describe a payload or named form inputs independently of the source version.
     *
     * @param non-empty-list<MediaContent> $content
     * @param list<Parameter> $fields
     */
    public function __construct(
        public string $name,
        public bool $required,
        public ?string $description,
        public array $content,
        public SourceTarget $rawSource,
        public SourceTarget $declaration,
        public array $fields = [],
    ) {
    }
}
