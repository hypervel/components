<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Eloquent\Fixtures;

use Hypervel\Http\Resources\JsonApi\JsonApiResource;

class ChirpResource extends JsonApiResource
{
    protected array $relationships = ['author'];
}
