<?php

declare(strict_types=1);

namespace Hypervel\Http\Resources;

use Hypervel\Support\Collection;
use JsonSerializable;

class MergeValue
{
    /**
     * The data to be merged.
     *
     * @var array<array-key, mixed>
     */
    public array $data;

    /**
     * Create a new merge value instance.
     *
     * @param array<array-key, mixed>|Collection<array-key, mixed>|JsonSerializable $data
     */
    public function __construct(Collection|JsonSerializable|array $data)
    {
        $this->data = match (true) {
            $data instanceof Collection => $data->all(),
            $data instanceof JsonSerializable => $data->jsonSerialize(),
            default => $data,
        };
    }
}
