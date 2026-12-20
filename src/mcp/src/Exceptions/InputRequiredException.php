<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Exceptions;

use Exception;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Mcp\Enums\ClientCapability;
use Hypervel\Mcp\Enums\ErrorCode;
use Hypervel\Mcp\Enums\ProtocolVersion;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Hypervel\Mcp\Transport\JsonRpcResponse;
use Hypervel\Support\Arr;
use InvalidArgumentException;

use function get_debug_type;
use function in_array;
use function is_array;
use function is_string;
use function sprintf;

class InputRequiredException extends Exception
{
    /**
     * @var array<int, string>
     */
    protected const array SUPPORTED_METHODS = ['tools/call', 'prompts/get', 'resources/read'];

    /**
     * Create an exception requesting additional client input.
     *
     * @param array<array-key, array{method: string, params?: array<string, mixed>}> $inputRequests
     * @param array<array-key, mixed> $inputResponses
     * @param array<string, mixed> $state
     */
    public function __construct(
        protected array $inputRequests,
        protected array $inputResponses = [],
        protected array $state = [],
    ) {
        parent::__construct('Additional input is required.');
    }

    /**
     * Get the pending client input requests.
     *
     * @return array<array-key, array{method: string, params?: array<string, mixed>}>
     */
    public function inputRequests(): array
    {
        return $this->inputRequests;
    }

    /**
     * Get the handler state to seal across rounds.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Convert the exception into an input-required JSON-RPC result.
     *
     * @throws JsonRpcException
     */
    public function toJsonRpcResponse(JsonRpcRequest $request, ?Request $carried = null): JsonRpcResponse
    {
        if (Coroutine::causedByCancellation($this)) {
            throw $this;
        }

        if (! in_array($request->method, static::SUPPORTED_METHODS, true)) {
            throw new JsonRpcException(
                "The [{$request->method}] method may not request additional input.",
                ErrorCode::INTERNAL_ERROR->value,
                $request->id,
            );
        }

        $this->assertProtocolSupportsInputRequests($request);
        $this->assertClientSupportsEveryInputRequest($request, $carried);

        $carried ??= $request->toRequest();

        return JsonRpcResponse::result($request->id, [
            'resultType' => 'input_required',
            'inputRequests' => (object) Arr::map(
                $this->inputRequests,
                fn (array $inputRequest): array => [
                    ...$inputRequest,
                    'params' => ($inputRequest['params'] ?? []) === [] ? (object) [] : $inputRequest['params'],
                ],
            ),
            'requestState' => $request->encodeRequestState(
                $this->inputResponses + $carried->inputResponses(),
                $this->state + $carried->state(),
                Arr::map($this->inputRequests, fn (array $inputRequest): string => $inputRequest['method']),
            ),
        ]);
    }

    /**
     * Verify that the negotiated protocol supports input-required results.
     *
     * @throws JsonRpcException
     */
    protected function assertProtocolSupportsInputRequests(JsonRpcRequest $request): void
    {
        if (! $request->isLegacy()) {
            return;
        }

        throw new JsonRpcException(
            sprintf('This request requires additional input, which needs protocol version [%s] or later.', ProtocolVersion::V2026_07_28->value),
            ErrorCode::INVALID_REQUEST->value,
            $request->id,
        );
    }

    /**
     * Verify that the client declared every capability required by the input requests.
     *
     * @throws JsonRpcException
     */
    protected function assertClientSupportsEveryInputRequest(JsonRpcRequest $request, ?Request $carried = null): void
    {
        $client = $carried ?? new Request(meta: $request->meta());
        $missing = [];

        foreach ($this->inputRequests as $inputRequest) {
            $capability = static::requiredCapability($inputRequest);

            if (! $client->clientSupports($capability)) {
                data_set($missing, $capability->value, (object) []);
            }
        }

        if ($missing === []) {
            return;
        }

        throw new JsonRpcException(
            'The client did not declare the capabilities this request requires.',
            ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY->value,
            $request->id,
            ['requiredCapabilities' => $missing],
        );
    }

    /**
     * Determine the client capability required for an input request.
     *
     * @param array<string, mixed> $inputRequest
     */
    protected static function requiredCapability(array $inputRequest): ClientCapability
    {
        $params = is_array($inputRequest['params'] ?? null) ? $inputRequest['params'] : [];
        $method = $inputRequest['method'] ?? null;

        return match ($method) {
            'elicitation/create' => ($params['mode'] ?? 'form') === 'url' ? ClientCapability::ElicitationUrl : ClientCapability::ElicitationForm,
            'sampling/createMessage' => isset($params['tools']) || isset($params['toolChoice']) ? ClientCapability::SamplingTools : ClientCapability::Sampling,
            'roots/list' => ClientCapability::Roots,
            default => throw new InvalidArgumentException(sprintf(
                'The [%s] input request is not supported. Input requests must be one of [elicitation/create, sampling/createMessage, roots/list].',
                is_string($method) ? $method : get_debug_type($method),
            )),
        };
    }
}
