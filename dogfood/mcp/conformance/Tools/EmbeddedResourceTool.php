<?php

declare(strict_types=1);

namespace Hypervel\Dogfood\Mcp\Conformance\Tools;

use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Tool;

class EmbeddedResourceTool extends Tool
{
    protected string $name = 'test_embedded_resource';

    protected string $description = 'Tests embedded resource content response';

    /**
     * Return the embedded resource fixture.
     */
    public function handle(Request $request): Response
    {
        return Response::text('This is an embedded resource content.')->asResource(
            uri: 'test://embedded-resource',
            mimeType: 'text/plain',
        );
    }
}
