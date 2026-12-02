<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

readonly class ResponseValue
{
    /**
     * Retain the decoder and any schema-based conversion without inventing a source schema.
     */
    public function __construct(public ResponseDecoder $decoder, public ?SchemaPath $path = null)
    {
    }
}
