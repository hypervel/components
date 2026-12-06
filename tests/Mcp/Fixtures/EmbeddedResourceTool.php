<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Fixtures;

use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\ResponseFactory;
use Hypervel\Mcp\Server\Tool;

class EmbeddedResourceTool extends Tool
{
    protected string $description = 'Returns the daily plan and standup notes inline.';

    /**
     * Return the daily plan and standup notes as embedded resources.
     */
    public function handle(Request $request): ResponseFactory
    {
        return Response::make([
            Response::text('Here are the notes.'),
            Response::embeddedResource(DailyPlanResource::class),
            Response::text('# Standup')->asResource('file:///notes/standup.md', 'text/markdown', ['audience' => ['assistant']]),
        ]);
    }
}
