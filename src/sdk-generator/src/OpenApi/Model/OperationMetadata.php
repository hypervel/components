<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourceTarget;

readonly class OperationMetadata
{
    /**
     * Describe an operation before its request and response graphs are loaded.
     *
     * @param list<string> $tags
     * @param array<string, SourceNode> $extensions
     */
    public function __construct(
        public string $source,
        public string $path,
        public string $method,
        public ?string $operationId,
        public array $tags,
        public bool $deprecated,
        public array $extensions,
        public SourceTarget $rawSource,
        public SourceTarget $occurrence,
        public PathItem $pathItem,
        public bool $additional = false,
    ) {
    }

    /**
     * Return the declared identifier or the operation's stable HTTP identity.
     */
    public function id(): string
    {
        return $this->operationId ?? "{$this->method} {$this->path}";
    }

    /**
     * Identify the exposed operation independently of a shared reference target.
     */
    public function key(): string
    {
        return $this->source . "\0" . $this->path . "\0" . $this->method;
    }
}
