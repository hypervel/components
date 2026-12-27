<?php

declare(strict_types=1);

namespace Hypervel\Tests\Saloon\Fixtures\Connectors;

use Hypervel\Saloon\Http\Connector;

class CustomBaseUrlConnector extends Connector
{
    /**
     * Create a new connector instance.
     */
    public function __construct(protected string $baseUrl = '')
    {
    }

    /**
     * Define the base URL of the API.
     */
    public function resolveBaseUrl(): string
    {
        return $this->baseUrl;
    }
}
