<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Methods;

use Generator;
use Hypervel\Container\Container;
use Hypervel\Mcp\Exceptions\JsonRpcException;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\ResponseFactory;
use Hypervel\Mcp\Server\Contracts\Method;
use Hypervel\Mcp\Server\Methods\Concerns\InteractsWithResponses;
use Hypervel\Mcp\Server\Methods\Concerns\ResolvesPrompts;
use Hypervel\Mcp\Server\Prompt;
use Hypervel\Mcp\Server\ServerContext;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Hypervel\Mcp\Transport\JsonRpcResponse;
use InvalidArgumentException;
use stdClass;

use function implode;
use function is_array;
use function is_iterable;
use function is_string;

class GetPrompt implements Method
{
    use InteractsWithResponses;
    use ResolvesPrompts;

    /**
     * Invoke the requested prompt.
     *
     * @return Generator<JsonRpcResponse>|JsonRpcResponse
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $name = $request->get('name');

        if ($name !== null && ! is_string($name)) {
            throw new JsonRpcException('The [name] parameter must be a string.', -32602, $request->id);
        }

        try {
            $prompt = $this->resolvePrompt($name, $context);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new JsonRpcException($invalidArgumentException->getMessage(), -32602, $request->id);
        }

        $this->validateRequiredArguments($prompt, $request);

        // @phpstan-ignore argument.type (concrete prompts declare handle with their own injected parameters)
        $response = $this->callHandler(fn (): mixed => Container::getInstance()->call([$prompt, 'handle']), $request);

        return is_iterable($response)
            ? $this->toJsonRpcStreamedResponse($request, $response, $this->serializable($prompt))
            : $this->toJsonRpcResponse($request, $response, $this->serializable($prompt));
    }

    /**
     * Validate that all required prompt arguments are present.
     *
     * @throws JsonRpcException
     */
    protected function validateRequiredArguments(Prompt $prompt, JsonRpcRequest $request): void
    {
        $arguments = $request->get('arguments');
        $arguments = match (true) {
            is_array($arguments) => $arguments,
            $arguments instanceof stdClass => (array) $arguments,
            default => [],
        };
        $missing = [];

        foreach ($prompt->arguments() as $argument) {
            if ($argument->required && ! isset($arguments[$argument->name])) {
                $missing[] = $argument->name;
            }
        }

        if ($missing !== []) {
            throw new JsonRpcException(
                'Missing required arguments [' . implode(', ', $missing) . "] for prompt [{$prompt->name()}].",
                -32602,
                $request->id,
            );
        }
    }

    /**
     * Create the serializer for prompt responses.
     *
     * @return callable(ResponseFactory): array<string, mixed>
     */
    protected function serializable(Prompt $prompt): callable
    {
        return fn (ResponseFactory $factory): array => $factory->mergeMeta([
            'description' => $prompt->description(),
            'messages' => $factory->responses()->map(fn (Response $response): array => [
                'role' => $response->role()->value,
                'content' => $response->content()->toPrompt($prompt),
            ])->all(),
        ]);
    }
}
