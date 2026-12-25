<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Traits\Request;

use Hypervel\Saloon\Http\Response;

/** @template-covariant TDto */
trait CreatesDtoFromResponse
{
    /**
     * Create a data object from the response.
     *
     * @return TDto
     */
    public function createDtoFromResponse(Response $response): mixed
    {
        return null; // @phpstan-ignore return.type (a request or connector that declares a data object overrides this)
    }
}
