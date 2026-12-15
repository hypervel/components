<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Http\Controllers;

use Hypervel\Http\Response;

class HandleTenantCorsPreflight
{
    /**
     * Return an empty preflight response for path-resolved tenant CORS routes.
     */
    public function __invoke(): Response
    {
        return new Response('', 204);
    }
}
