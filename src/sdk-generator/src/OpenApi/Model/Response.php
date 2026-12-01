<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class Response
{
    /**
     * Describe one selected response while retaining uninterpreted source metadata.
     *
     * @param array<array-key, Header> $headers
     * @param list<MediaContent> $content
     */
    public function __construct(
        public string $status,
        public string $description,
        public array $headers,
        public array $content,
        public SourceTarget $rawSource,
        public SourceTarget $declaration,
    ) {
    }
}
