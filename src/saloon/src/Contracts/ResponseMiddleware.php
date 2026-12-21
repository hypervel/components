<?php

declare(strict_types=1);

namespace Hypervel\Saloon\Contracts;

use Hypervel\Saloon\Http\Response;

interface ResponseMiddleware
{
    /**
     * Handle an incoming response.
     *
     * @param Response<mixed> $response
     * @return null|Response<mixed>
     */
    public function __invoke(Response $response): ?Response;
}
