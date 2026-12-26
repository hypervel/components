<?php

declare(strict_types=1);

namespace Hypervel\HttpServer\Events;

use Hypervel\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class RequestTerminated extends Event
{
    /**
     * Create a new event instance.
     */
    public function __construct(
        Request $request,
        public Response $response,
        ?Throwable $exception = null,
        string $server = 'http',
    ) {
        parent::__construct($request, $exception, $server);
    }
}
