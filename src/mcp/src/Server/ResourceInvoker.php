<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server;

use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server\Contracts\HasUriTemplate;
use Hypervel\Mcp\Server\Methods\Concerns\InteractsWithResponses;
use InvalidArgumentException;
use Traversable;

use function array_merge;
use function iterator_to_array;

class ResourceInvoker
{
    use InteractsWithResponses;

    /**
     * Create the request a resource handler receives for the given URI.
     *
     * @throws BindingResolutionException
     */
    public function request(Resource $resource, string $uri): Request
    {
        return $this->withUri(Container::getInstance()->make(Request::class), $resource, $uri);
    }

    /**
     * Invoke a resource handler with a request for the given URI.
     *
     * @throws BindingResolutionException
     */
    public function invoke(Resource $resource, string $uri): mixed
    {
        return RequestContext::run($this->request($resource, $uri), function () use ($resource): mixed {
            if ($resource instanceof AppResource) {
                CoroutineContext::set(RequestContext::LIBRARY_SCRIPTS_CONTEXT_KEY, $resource->libraryScripts());
            }

            // @phpstan-ignore argument.type (concrete resources declare handle with their own injected parameters)
            return Container::getInstance()->call([$resource, 'handle']);
        });
    }

    /**
     * Read a resource's single content item for embedding in another response.
     *
     * @throws BindingResolutionException
     */
    public function read(Resource $resource, string $uri): Response
    {
        return $this->readUsing($resource, $uri, static fn (Response $response): Response => $response);
    }

    /**
     * Pass the single resource response to a callback under the resource's request.
     *
     * @internal
     * @template TResult
     * @param callable(Response): TResult $callback
     * @return TResult
     * @throws BindingResolutionException
     */
    public function readUsing(Resource $resource, string $uri, callable $callback): mixed
    {
        // The calling invocation's arguments belong to it, not the resource; metadata, answers, and state carry over.
        $parentRequest = CoroutineContext::get(Request::class);
        $request = new Request(meta: $parentRequest instanceof Request ? $parentRequest->meta() : null);

        if ($parentRequest instanceof Request) {
            $request->setInputResponses($parentRequest->inputResponses());
            $request->shareStateWith($parentRequest);
        }

        $request = $this->withUri($request, $resource, $uri);

        return RequestContext::run($request, function () use ($resource, $uri, $callback): mixed {
            $result = $this->invoke($resource, $uri);
            $responses = $this->toResponseFactory($result instanceof Traversable ? iterator_to_array($result, false) : $result)
                ->responses()
                ->reject(fn (Response $response): bool => $response->isNotification())
                ->values();

            $error = $responses->first(fn (Response $response): bool => $response->isError());

            if ($error instanceof Response) {
                return $callback($error);
            }

            if ($responses->count() !== 1) {
                throw new InvalidArgumentException("Resource [{$uri}] must return exactly one content item to be embedded, but returned {$responses->count()}.");
            }

            return $callback($responses->sole());
        });
    }

    /**
     * Point a request at the URI, adding the resource template's variables.
     */
    protected function withUri(Request $request, Resource $resource, string $uri): Request
    {
        $request->setUri($uri);

        if ($resource instanceof HasUriTemplate) {
            $request->merge($resource->uriTemplate()->match($uri) ?? []);
        }

        return $request;
    }

    /**
     * Get the contents entry for a resource response.
     *
     * @return array<string, mixed>
     */
    public function contents(Resource $resource, string $uri, Response $response): array
    {
        $content = [
            ...$response->content()->toResource($resource),
            'uri' => $uri,
        ];

        $appMeta = $resource instanceof AppResource ? $resource->resolvedAppMeta() : null;

        if ($appMeta !== null && $appMeta !== []) {
            $content['_meta'] = array_merge($content['_meta'] ?? [], [
                'ui' => $appMeta,
            ]);
        }

        return $content;
    }
}
