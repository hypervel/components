<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Methods\Concerns;

use Generator;
use Hypervel\Auth\Access\AuthorizationException;
use Hypervel\Auth\AuthenticationException;
use Hypervel\Context\CoroutineContext;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Mcp\Exceptions\InputRequiredException;
use Hypervel\Mcp\Exceptions\JsonRpcException;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\ResponseFactory;
use Hypervel\Mcp\Server\Content\Notification;
use Hypervel\Mcp\Server\Contracts\Errable;
use Hypervel\Mcp\Support\ValidationMessages;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Hypervel\Mcp\Transport\JsonRpcResponse;
use Hypervel\Support\Arr;
use Hypervel\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

use function count;
use function is_array;
use function is_int;
use function is_string;
use function str_contains;

trait InteractsWithResponses
{
    /**
     * Serialize a response as a protocol result.
     *
     * @param array<int, Response|ResponseFactory|string>|Response|ResponseFactory|string $response
     *
     * @throws JsonRpcException
     */
    protected function toJsonRpcResponse(JsonRpcRequest $request, Response|ResponseFactory|array|string $response, callable $serializable): JsonRpcResponse
    {
        $responseFactory = $this->toResponseFactory($response);

        $responseFactory->responses()->each(function (Response $response) use ($request): void {
            if (! $this instanceof Errable && $response->isError()) {
                throw new JsonRpcException(
                    $response->content()->__toString(),
                    -32603,
                    $request->id,
                );
            }
        });

        return JsonRpcResponse::result($request->id, $serializable($responseFactory));
    }

    /**
     * Stream notifications followed by the completed protocol result.
     *
     * @param iterable<Response|ResponseFactory|string> $responses
     * @return Generator<JsonRpcResponse>
     */
    protected function toJsonRpcStreamedResponse(JsonRpcRequest $request, iterable $responses, callable $serializable): Generator
    {
        /** @var array<int, Response|ResponseFactory|string> $pendingResponses */
        $pendingResponses = [];

        try {
            foreach ($responses as $response) {
                if ($response instanceof Response && $response->isNotification()) {
                    /** @var Notification $content */
                    $content = $response->content();

                    $notification = $content->toArray();

                    if ($notification['method'] === 'notifications/progress') {
                        $progressToken = $request->meta()['progressToken'] ?? null;

                        if (! is_string($progressToken) && ! is_int($progressToken)) {
                            continue;
                        }

                        $notification['params'] = ['progressToken' => $progressToken, ...Arr::except($notification['params'], 'progressToken')];
                    }

                    yield JsonRpcResponse::notification(...$notification);

                    continue;
                }

                $pendingResponses[] = $response;
            }
        } catch (InputRequiredException $inputRequiredException) {
            $currentRequest = CoroutineContext::get(Request::class);

            yield $inputRequiredException->toJsonRpcResponse(
                $request,
                $currentRequest instanceof Request ? $currentRequest : null,
            );

            return;
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            if ($this instanceof Errable) {
                yield $this->toJsonRpcResponse(
                    $request,
                    $this->toErrorResponse($throwable),
                    $serializable,
                );

                return;
            }

            throw $this->toJsonRpcException($throwable, $request->id);
        }

        yield $this->toJsonRpcResponse($request, $pendingResponses, $serializable);
    }

    /**
     * Call a handler and convert ordinary failures to protocol errors.
     */
    protected function callHandler(callable $handler, JsonRpcRequest $request): mixed
    {
        try {
            return $handler();
        } catch (InputRequiredException $inputRequiredException) {
            throw $inputRequiredException;
        } catch (Throwable $throwable) {
            if (Coroutine::causedByCancellation($throwable)) {
                throw $throwable;
            }

            if ($this instanceof Errable) {
                return $this->toErrorResponse($throwable);
            }

            throw $this->toJsonRpcException($throwable, $request->id);
        }
    }

    /**
     * Convert a handler failure to a protocol exception.
     */
    protected function toJsonRpcException(Throwable $e, mixed $requestId): JsonRpcException
    {
        if ($e instanceof ValidationException) {
            return new JsonRpcException(ValidationMessages::from($e), -32602, $requestId);
        }

        return new JsonRpcException($this->toErrorMessage($e), -32603, $requestId);
    }

    /**
     * Convert a tool failure to an error response.
     */
    protected function toErrorResponse(Throwable $e): Response
    {
        if ($e instanceof ValidationException) {
            return Response::error(ValidationMessages::from($e));
        }

        if ($e instanceof AuthenticationException || $e instanceof AuthorizationException) {
            return Response::error($e->getMessage());
        }

        return Response::error($this->toErrorMessage($e));
    }

    /**
     * Report an internal error and choose its public message.
     */
    protected function toErrorMessage(Throwable $e): string
    {
        if (config()->boolean('app.debug')) {
            return $e->getMessage();
        }

        report($e);

        return 'An internal server error occurred.';
    }

    /**
     * Determine whether a response string contains binary data.
     */
    protected function isBinary(string $content): bool
    {
        return str_contains($content, "\0");
    }

    /**
     * Normalize handler output to a response factory.
     *
     * @param array<int, Response|ResponseFactory|string>|Response|ResponseFactory|string $response
     */
    private function toResponseFactory(Response|ResponseFactory|array|string $response): ResponseFactory
    {
        $responseFactory = is_array($response) && count($response) === 1
            ? Arr::first($response)
            : $response;

        if ($responseFactory instanceof ResponseFactory) {
            return $responseFactory;
        }

        $items = is_array($responseFactory) ? $responseFactory : [$responseFactory];

        $responses = [];
        $factories = [];

        foreach ($items as $item) {
            if ($item instanceof ResponseFactory) {
                foreach ($item->responses() as $nested) {
                    $responses[] = $nested;
                }

                $factories[] = $item;
            } elseif ($item instanceof Response) {
                $responses[] = $item;
            } elseif (is_string($item)) {
                $responses[] = $this->isBinary($item) ? Response::blob($item) : Response::text($item);
            } else {
                throw new InvalidArgumentException('Response must be a Response instance, ResponseFactory instance or string');
            }
        }

        $factory = new ResponseFactory($responses);

        foreach ($factories as $item) {
            if (($meta = $item->getMeta()) !== null) {
                $factory->withMeta($meta);
            }

            if (($structuredContent = $item->getStructuredContent()) !== null) {
                $factory->withStructuredContent($structuredContent);
            }
        }

        return $factory;
    }
}
