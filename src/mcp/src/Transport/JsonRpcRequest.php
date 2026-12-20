<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Transport;

use Closure;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Encryption\DecryptException;
use Hypervel\Mcp\Enums\ErrorCode;
use Hypervel\Mcp\Enums\MetaKey;
use Hypervel\Mcp\Enums\RequestHeader;
use Hypervel\Mcp\Exceptions\JsonRpcException;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Server\Elicitations\ElicitResponse;
use Hypervel\Mcp\Support\ValidationMessages;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Validator;
use Hypervel\Validation\ValidationException;
use JsonException;
use stdClass;

use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_map;
use function get_object_vars;
use function hash;
use function hash_equals;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function method_exists;
use function property_exists;

class JsonRpcRequest
{
    protected const int REQUEST_STATE_TTL = 3600;

    /**
     * The callback used to resolve an additional scope for sealed request state.
     *
     * @var null|Closure(): ?string
     */
    protected static ?Closure $stateScopeResolver = null;

    private ?string $scope = null;

    private ?string $server = null;

    private ?stdClass $decodedSource = null;

    /**
     * @internal
     */
    public ?string $source = null;

    /**
     * Create a JSON-RPC request.
     *
     * @param array<string, mixed> $params
     */
    public function __construct(
        public int|string $id,
        public string $method,
        public array $params,
    ) {
    }

    /**
     * Parse a JSON-RPC request.
     *
     * @param array{id: mixed, jsonrpc?: mixed, method?: mixed, params?: mixed} $jsonRequest
     *
     * @throws JsonRpcException
     */
    public static function from(array $jsonRequest): static
    {
        $requestId = $jsonRequest['id'];

        if (! is_int($jsonRequest['id']) && ! is_string($jsonRequest['id'])) {
            throw new JsonRpcException('Invalid Request: The [id] member must be a string, number.', -32600, $requestId);
        }

        if (! isset($jsonRequest['jsonrpc']) || $jsonRequest['jsonrpc'] !== '2.0') {
            throw new JsonRpcException('Invalid Request: The [jsonrpc] member must be exactly [2.0].', -32600, $requestId);
        }

        if (! isset($jsonRequest['method']) || ! is_string($jsonRequest['method'])) {
            throw new JsonRpcException('Invalid Request: The [method] member is required and must be a string.', -32600, $requestId);
        }

        if (array_key_exists('params', $jsonRequest) && ! self::isObject($jsonRequest['params'])) {
            throw new JsonRpcException('Invalid params: The [params] member must be an object.', -32602, $requestId);
        }

        return new static(
            id: $requestId,
            method: $jsonRequest['method'],
            params: $jsonRequest['params'] ?? [],
        );
    }

    /**
     * Determine whether a decoded value represents a parameter object.
     */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    /**
     * Get the pagination cursor.
     */
    public function cursor(): ?string
    {
        $cursor = $this->get('cursor');

        if ($cursor !== null && ! is_string($cursor)) {
            throw new JsonRpcException('Invalid params: The [cursor] member must be a string.', -32602, $this->id);
        }

        return $cursor;
    }

    /**
     * Get the requested positive page size.
     */
    public function perPage(): ?int
    {
        $perPage = $this->get('per_page');

        if ($perPage !== null && (! is_int($perPage) || $perPage < 1)) {
            throw new JsonRpcException('Invalid params: The [per_page] member must be a positive integer.', -32602, $this->id);
        }

        return $perPage;
    }

    /**
     * Get a request parameter.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->params[$key] ?? $default;
    }

    /**
     * Validate the request parameters.
     *
     * Use this in custom JSON-RPC method handlers registered with Server::addMethod(). Tools,
     * prompts and resources validate their arguments through Hypervel\Mcp\Request instead.
     *
     * @param array<string, mixed> $rules
     * @return array<string, mixed>
     *
     * @throws JsonRpcException
     */
    public function validate(array $rules): array
    {
        try {
            return Validator::make($this->params, $rules)->validate();
        } catch (ValidationException $validationException) {
            throw new JsonRpcException(ValidationMessages::from($validationException), ErrorCode::INVALID_PARAMS->value, $this->id);
        }
    }

    /**
     * Get the request metadata.
     *
     * @return null|array<string, mixed>
     */
    public function meta(): ?array
    {
        return isset($this->params['_meta']) && self::isObject($this->params['_meta']) ? $this->params['_meta'] : null;
    }

    /**
     * Determine whether the request uses a legacy protocol version.
     */
    public function isLegacy(): bool
    {
        // These methods are modern-only; missing metadata is a validation error, not a legacy request.
        if (in_array($this->method, ['server/discover', 'subscriptions/listen'], true)) {
            return false;
        }

        $meta = $this->meta() ?? [];

        return ! array_key_exists(MetaKey::PROTOCOL_VERSION->value, $meta)
            && ! array_key_exists(MetaKey::CLIENT_CAPABILITIES->value, $meta);
    }

    /**
     * Get the HTTP headers mirroring request parameters.
     *
     * @return array<string, string>
     */
    public function mirroredHeaders(): array
    {
        $headers = [RequestHeader::METHOD->value => $this->method];

        if (($name = $this->name()) !== null) {
            $headers[RequestHeader::NAME->value] = (string) new HeaderValue($name);
        }

        return $headers;
    }

    /**
     * Get the tool, prompt or resource name, or the task id.
     */
    public function name(): ?string
    {
        $key = $this->nameKey();

        if ($key === null) {
            return null;
        }

        $name = $this->get($key);

        return is_string($name) ? $name : null;
    }

    /**
     * Determine whether the method requires a name header.
     */
    public function requiresName(): bool
    {
        return $this->nameKey() !== null;
    }

    /**
     * Get the parameter mirrored by the name header.
     */
    private function nameKey(): ?string
    {
        return match ($this->method) {
            'tools/call', 'prompts/get' => 'name',
            'resources/read' => 'uri',
            'tasks/get', 'tasks/update', 'tasks/cancel' => 'taskId',
            default => null,
        };
    }

    /**
     * Bind the request to the server class handling it.
     */
    public function forServer(string $server): static
    {
        $this->server = $server;
        $this->scope = null;

        return $this;
    }

    /**
     * Convert the protocol arguments to an application request.
     */
    public function toRequest(): Request
    {
        if (array_key_exists('arguments', $this->params)) {
            $arguments = $this->params['arguments'];

            if (! is_array($arguments) && ! $arguments instanceof stdClass) {
                throw new JsonRpcException('Invalid params: The [arguments] member must be an object.', -32602, $this->id);
            }
        } else {
            $arguments = [];
        }

        $payload = $this->requestState();
        $inputResponses = $this->inputResponses();

        $sealed = is_array($payload['inputResponses'] ?? null) ? $payload['inputResponses'] : [];
        $issued = is_array($payload['issued'] ?? null) ? $payload['issued'] : [];

        $answered = array_intersect_key($inputResponses, $issued);

        foreach ($answered as $key => $inputResponse) {
            if ($issued[$key] === 'elicitation/create') {
                try {
                    ElicitResponse::from($inputResponse);
                } catch (JsonRpcException $jsonRpcException) {
                    throw new JsonRpcException($jsonRpcException->getMessage(), -32602, $this->id);
                }
            }
        }

        $request = new Request(
            arguments: (array) $arguments,
            meta: $this->meta(),
            inputResponses: $sealed + $answered,
            state: is_array($payload['state'] ?? null) ? $payload['state'] : [],
        );
        $request->setSource($this->source);

        if (! $arguments instanceof stdClass && ! $request->isObject()) {
            throw new JsonRpcException('Invalid params: The [arguments] member must be an object.', -32602, $this->id);
        }

        return $request;
    }

    /**
     * Extract and validate client input responses from request parameters.
     *
     * @return array<array-key, mixed>
     */
    private function inputResponses(): array
    {
        if (! array_key_exists('inputResponses', $this->params)) {
            return [];
        }

        $inputResponses = $this->params['inputResponses'];
        $decoded = $this->decodedSource();
        $rawInputResponses = ($decoded->params ?? null) instanceof stdClass
            ? ($decoded->params->inputResponses ?? null)
            : null;

        $isValidContainer = match (true) {
            $inputResponses instanceof stdClass => true,
            ! is_array($inputResponses) => false,
            $this->source !== null => $rawInputResponses instanceof stdClass,
            default => self::isObject($inputResponses),
        };

        if (! $isValidContainer) {
            throw new JsonRpcException('Invalid params: The [inputResponses] member must be an object.', -32602, $this->id);
        }

        $responses = (array) $inputResponses;

        foreach ($responses as $key => $inputResponse) {
            $rawEntry = $rawInputResponses instanceof stdClass ? ($rawInputResponses->{(string) $key} ?? null) : null;

            $isValidEntry = match (true) {
                $inputResponse instanceof stdClass => true,
                ! is_array($inputResponse) => false,
                $this->source !== null => $rawEntry instanceof stdClass,
                default => self::isObject($inputResponse),
            };

            if (! $isValidEntry) {
                throw new JsonRpcException("Invalid params: The [inputResponses.{$key}] member must be an object.", -32602, $this->id);
            }

            if ($inputResponse instanceof stdClass) {
                $responses[$key] = (array) $inputResponse;
            }
        }

        return $responses;
    }

    /**
     * Encrypt and seal input responses, handler state, and issued requests for the next round.
     *
     * @param array<array-key, mixed> $inputResponses
     * @param array<string, mixed> $state
     * @param array<array-key, string> $issued
     */
    public function encodeRequestState(array $inputResponses, array $state = [], array $issued = []): string
    {
        return encrypt(json_encode([
            'scope' => $this->scope(),
            'expiresAt' => now()->getTimestamp() + static::REQUEST_STATE_TTL,
            'inputResponses' => $inputResponses,
            'state' => $state,
            'issued' => $issued,
        ], JSON_THROW_ON_ERROR), false);
    }

    /**
     * Decrypt and verify the sealed request state from request parameters.
     *
     * @return array<string, mixed>
     */
    private function requestState(): array
    {
        if (! array_key_exists('requestState', $this->params)) {
            return [];
        }

        $requestState = $this->params['requestState'];

        if (! is_string($requestState)) {
            throw new JsonRpcException('Invalid params: The [requestState] member must be a string.', -32602, $this->id);
        }

        try {
            $payload = json_decode(decrypt($requestState, false), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw new JsonRpcException('Invalid params: The [requestState] member failed integrity verification.', -32602, $this->id);
        }

        if (! is_array($payload) || ! hash_equals($this->scope(), is_string($payload['scope'] ?? null) ? $payload['scope'] : '')) {
            throw new JsonRpcException('Invalid params: The [requestState] member was issued for a different request.', -32602, $this->id);
        }

        if (! is_int($payload['expiresAt'] ?? null) || $payload['expiresAt'] < now()->getTimestamp()) {
            throw new JsonRpcException('Invalid params: The [requestState] member has expired.', -32602, $this->id);
        }

        return $payload;
    }

    /**
     * Decode the raw JSON-RPC message lazily so wire shapes can be inspected without re-parsing.
     */
    private function decodedSource(): ?stdClass
    {
        if ($this->source === null) {
            return null;
        }

        if ($this->decodedSource !== null) {
            return $this->decodedSource;
        }

        $decoded = json_decode($this->source, flags: JSON_THROW_ON_ERROR);

        return $this->decodedSource = $decoded instanceof stdClass ? $decoded : null;
    }

    /**
     * Compute the request binding hash used to scope sealed state.
     */
    private function scope(): string
    {
        if ($this->scope !== null) {
            return $this->scope;
        }

        $user = (new Request)->user();
        $decoded = $this->decodedSource();

        if ($decoded !== null && ($decoded->params ?? null) instanceof stdClass && property_exists($decoded->params, 'arguments')) {
            $arguments = $decoded->params->arguments;
        } else {
            $arguments = $this->get('arguments');
            $arguments = match (true) {
                $arguments === null || $arguments === [] => (object) [],
                is_array($arguments), $arguments instanceof stdClass => $arguments,
                default => (object) [],
            };
        }

        return $this->scope = hash('sha256', json_encode([
            $this->server,
            $this->method,
            $this->get('name'),
            $this->get('uri'),
            self::canonicalize($arguments),
            $user?->getAuthIdentifier(),
            $user instanceof Authenticatable && method_exists($user, 'token') ? data_get($user->token(), 'client_id') : null,
            static::$stateScopeResolver !== null ? (static::$stateScopeResolver)() : null,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Normalize values recursively so equivalent objects hash identically while preserving object vs list shapes.
     */
    private static function canonicalize(mixed $value): mixed
    {
        if (is_array($value) && array_is_list($value)) {
            return array_map(self::canonicalize(...), $value);
        }

        if ($value instanceof stdClass || is_array($value)) {
            $properties = $value instanceof stdClass ? get_object_vars($value) : $value;
            ksort($properties, SORT_STRING);

            return (object) array_map(self::canonicalize(...), $properties);
        }

        return $value;
    }

    /**
     * Convert the request to an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $this->id,
            'method' => $this->method,
            ...$this->params === [] ? [] : ['params' => $this->params],
        ];
    }

    /**
     * Encode the request as JSON.
     */
    public function toJson(int $options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Register the callback that resolves an additional scope for sealed request state.
     *
     * The callback persists in shared static state for the worker lifetime and
     * runs on every request state scope calculation across all coroutines.
     *
     * @internal
     *
     * @param null|Closure(): ?string $resolver
     */
    #[BootOnly]
    public static function resolveStateScopeUsing(?Closure $resolver): void
    {
        static::$stateScopeResolver = $resolver;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$stateScopeResolver = null;
    }
}
