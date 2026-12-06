<?php

declare(strict_types=1);

namespace Hypervel\Routing\Matching;

use Hypervel\Http\Request;
use Hypervel\Routing\Route;

use function is_null;

class PortValidator implements ValidatorInterface
{
    /**
     * Validate a given rule against a route and request.
     */
    public function matches(Route $route, Request $request): bool
    {
        $port = $route->getPort();

        if (is_null($port)) {
            return true;
        }

        return $port === $request->server->getInt('SERVER_PORT');
    }
}
