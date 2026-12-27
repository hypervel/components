<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Saloon\Fixtures\Requests;

use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\SoloRequest;

class SoloErrorRequest extends SoloRequest
{
    /**
     * Define the HTTP method.
     */
    protected Method $method = Method::GET;

    /**
     * Create a new request instance.
     *
     * Use the URL of the local test server.
     */
    public function __construct(protected string $serverUrl)
    {
    }

    /**
     * Define the endpoint for the request.
     */
    public function resolveEndpoint(): string
    {
        return $this->serverUrl . '/error';
    }
}
