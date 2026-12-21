<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Traits\Responses;

use Hypervel\Saloon\Contracts\DataObjects\WithResponse;
use Hypervel\Saloon\Http\Response;

/**
 * @phpstan-require-implements WithResponse
 */
trait HasResponse
{
    /**
     * The original response.
     *
     * @var Response<mixed>
     */
    protected Response $response;

    /**
     * Set the response on the data object.
     */
    public function setResponse(Response $response): static
    {
        $this->response = $response;

        return $this;
    }

    /**
     * Get the response on the data object.
     */
    public function getResponse(): Response
    {
        return $this->response;
    }
}
