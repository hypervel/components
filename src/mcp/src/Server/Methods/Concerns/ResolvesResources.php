<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Methods\Concerns;

use Hypervel\Mcp\Server\Contracts\HasUriTemplate;
use Hypervel\Mcp\Server\Resource;
use Hypervel\Mcp\Server\ServerContext;
use InvalidArgumentException;

trait ResolvesResources
{
    /**
     * Resolve a resource by URI or URI template.
     *
     * @phpstan-assert non-empty-string $uri
     */
    protected function resolveResource(?string $uri, ServerContext $context): Resource
    {
        if ($uri === null || $uri === '') {
            throw new InvalidArgumentException('Missing [uri] parameter.');
        }

        $resource = $context->resources()->first(fn (Resource $resource): bool => $resource->uri() === $uri)
            ?? $context->resourceTemplates()->first(function (Resource&HasUriTemplate $resource) use ($uri): bool {
                $template = $resource->uriTemplate();

                return (string) $template === $uri || $template->match($uri) !== null;
            })
            ?? $context->skillResource($uri);

        if (! $resource) {
            throw new InvalidArgumentException("Resource [{$uri}] not found.");
        }

        return $resource;
    }
}
