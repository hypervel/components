<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Methods;

use Generator;
use Hypervel\Contracts\Container\BindingResolutionException;
use Hypervel\Mcp\Enums\ErrorCode;
use Hypervel\Mcp\Exceptions\JsonRpcException;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\ResponseFactory;
use Hypervel\Mcp\Server\Contracts\Method;
use Hypervel\Mcp\Server\Methods\Concerns\InteractsWithResponses;
use Hypervel\Mcp\Server\Methods\Concerns\ResolvesResources;
use Hypervel\Mcp\Server\RequestContext;
use Hypervel\Mcp\Server\Resource;
use Hypervel\Mcp\Server\ResourceInvoker;
use Hypervel\Mcp\Server\ServerContext;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Hypervel\Mcp\Transport\JsonRpcResponse;
use InvalidArgumentException;

use function array_merge;
use function is_iterable;
use function is_string;

class ReadResource implements Method
{
    use InteractsWithResponses;
    use ResolvesResources;

    /**
     * Read the requested resource.
     *
     * @return Generator<JsonRpcResponse>|JsonRpcResponse
     *
     * @throws BindingResolutionException
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $uri = $request->get('uri');

        if ($uri !== null && ! is_string($uri)) {
            throw new JsonRpcException('The [uri] parameter must be a string.', ErrorCode::INVALID_PARAMS->value, $request->id);
        }

        try {
            $resource = $this->resolveResource($uri, $context);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new JsonRpcException(
                $invalidArgumentException->getMessage(),
                ErrorCode::INVALID_PARAMS->value,
                $request->id,
                is_string($uri) && $uri !== '' ? ['uri' => $uri] : null,
            );
        }

        $invoker = new ResourceInvoker;
        $resourceRequest = $invoker->request($resource, $uri);

        $context->resolvedResource = $resource;
        $context->resolvedResourceRequest = $resourceRequest;

        return RequestContext::run($resourceRequest, function () use ($invoker, $resource, $uri, $request): Generator|JsonRpcResponse {
            $response = $this->callHandler(fn (): mixed => $invoker->invoke($resource, $uri), $request);

            return is_iterable($response)
                ? $this->toJsonRpcStreamedResponse($request, $response, $this->serializable($resource, $uri))
                : $this->toJsonRpcResponse($request, $response, $this->serializable($resource, $uri));
        });
    }

    /**
     * Create the serializer for a resource response.
     *
     * @return callable(ResponseFactory): array<string, mixed>
     */
    protected function serializable(Resource $resource, string $uri): callable
    {
        $invoker = new ResourceInvoker;

        return fn (ResponseFactory $factory): array => $factory->mergeMeta([
            'contents' => $factory->responses()
                ->map(fn (Response $response): array => $invoker->contents($resource, $uri, $response))
                ->all(),
        ]);
    }
}
