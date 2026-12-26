<?php

declare(strict_types=1);

namespace Hypervel\HttpServer\Events;

use Hypervel\Http\Request;

class RequestReceived extends Event
{
    /**
     * Create a new event instance.
     */
    public function __construct(Request $request, string $server = 'http')
    {
        parent::__construct($request, server: $server);
    }
}
