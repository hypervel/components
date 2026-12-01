<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

readonly class SourceDocument
{
    /**
     * Retain a decoded document and the hash of its original file bytes.
     */
    public function __construct(
        public SourceNode $root,
        public string $hash,
    ) {
    }
}
