<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Generator;
use Hypervel\SdkGenerator\Definition\ResponseConfiguration;
use Hypervel\SdkGenerator\Definition\Transport;
use Hypervel\SdkGenerator\OpenApi\SourceNode;

readonly class CompiledOperation
{
    /**
     * Retain an ordinary request or named variant without mutating its source operation.
     *
     * @param list<CompiledParameter> $parameters
     * @param list<array{parameter: CompiledParameter, value: SourceNode}> $fixedParameters
     */
    public function __construct(
        public OperationMetadata $source,
        public ?string $variant,
        public array $parameters,
        public array $fixedParameters,
        public ?CompiledRequestBody $body,
        public ResponseSet $responses,
        public ?ResponseConfiguration $responsePolicy,
        public SecurityRequirements $security,
        public ?Server $server,
        public Transport $transport,
        public bool $inheritPagination = true,
        public ?CompiledPagination $pagination = null,
    ) {
    }

    /**
     * Attach a selected protocol without changing the operation shared by variants.
     */
    public function withPagination(CompiledPagination $pagination): self
    {
        return new self(
            $this->source,
            $this->variant,
            $this->parameters,
            $this->fixedParameters,
            $this->body,
            $this->responses,
            $this->responsePolicy,
            $this->security,
            $this->server,
            $this->transport,
            $this->inheritPagination,
            $pagination,
        );
    }

    /**
     * Expose only schema roots consumed by this request and its selected response values.
     *
     * @return Generator<int, SchemaUse>
     */
    public function schemaUses(): Generator
    {
        foreach ($this->parameters as $parameter) {
            if ($parameter->schema !== null) {
                yield $parameter->schema;
            }
        }

        yield from $this->body?->schemaUses() ?? [];

        foreach ($this->responses->branches as $response) {
            if ($response->value->path?->schema !== null) {
                yield $response->value->path->schema;
            }
        }

        foreach ($this->pagination->responses ?? [] as $response) {
            if ($response->items->schema !== null) {
                yield $response->items->schema;
            }
        }
    }
}
