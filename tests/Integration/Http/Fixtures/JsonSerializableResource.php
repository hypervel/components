<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Http\Fixtures;

use JsonSerializable;

class JsonSerializableResource implements JsonSerializable
{
    public function __construct(public mixed $resource)
    {
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->resource->id,
        ];
    }
}
