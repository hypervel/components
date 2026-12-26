<?php

declare(strict_types=1);

namespace Hypervel\Inertia;

use Hypervel\Http\Request;

class Controller
{
    /**
     * Handle the incoming request and render the Inertia response.
     * Renders the component and props defined in the route defaults.
     */
    public function __invoke(Request $request): Response
    {
        // @phpstan-ignore property.nonObject (a controller runs for a matched route)
        $defaults = $request->route()->defaults;

        return Inertia::render($defaults['component'], $defaults['props']);
    }
}
