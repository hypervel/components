<?php

declare(strict_types=1);

namespace Hypervel\Mcp;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\JsonSchema\JsonSchema as JsonSchemaFactory;
use Hypervel\Mcp\Enums\ClientCapability;
use Hypervel\Mcp\Enums\ElicitationAction;
use Hypervel\Mcp\Enums\Extension;
use Hypervel\Mcp\Enums\MetaKey;
use Hypervel\Mcp\Exceptions\InputRequiredException;
use Hypervel\Mcp\Server\Elicitations\ElicitResponse;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\Validator;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\InteractsWithData;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Validation\ValidationException;
use InvalidArgumentException;
use stdClass;

use function array_flip;
use function array_intersect_key;
use function array_is_list;
use function array_key_exists;
use function array_merge;
use function call_user_func;
use function func_get_args;
use function hash;
use function is_array;
use function is_bool;
use function is_null;
use function is_scalar;
use function json_decode;
use function json_encode;

/**
 * @implements Arrayable<array<array-key, mixed>>
 */
class Request implements Arrayable, Transient
{
    use Conditionable;
    use InteractsWithData;
    use Macroable;

    protected int $elicitations = 0;

    protected ?string $source = null;

    protected ?stdClass $decodedSource = null;

    /**
     * Create a request for an MCP operation.
     *
     * @param array<array-key, mixed> $arguments
     * @param null|array<string, mixed> $meta
     * @param array<array-key, mixed> $inputResponses
     * @param array<string, mixed> $state
     */
    public function __construct(
        protected array $arguments = [],
        protected ?array $meta = null,
        protected ?string $uri = null,
        protected array $inputResponses = [],
        protected array $state = [],
    ) {
    }

    /**
     * Get all or a subset of the arguments.
     *
     * @param null|array-key|array<array-key, string> $keys
     * @return array<array-key, mixed>
     */
    public function all(mixed $keys = null): array
    {
        if (is_null($keys)) {
            return $this->data();
        }

        return array_intersect_key($this->data(), array_flip(is_array($keys) ? $keys : func_get_args()));
    }

    /**
     * Retrieve an argument by its dot path.
     */
    protected function data(mixed $key = null, mixed $default = null): mixed
    {
        return data_get($this->arguments, $key, $default);
    }

    /**
     * Get an argument from the request.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data($key, $default);
    }

    /**
     * Merge arguments into the request.
     *
     * @param array<array-key, mixed> $data
     */
    public function merge(array $data): static
    {
        $this->arguments = array_merge($this->arguments, $data);

        return $this;
    }

    /**
     * Get the request arguments as an array.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->arguments;
    }

    /**
     * Validate the request arguments.
     *
     * @param array<string, mixed> $rules
     * @param array<string, mixed> $messages
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $rules, array $messages = [], array $attributes = []): array
    {
        return Validator::validate($this->all(), $rules, $messages, $attributes);
    }

    /**
     * Get the authenticated user.
     */
    public function user(?string $guard = null): ?Authenticatable
    {
        $auth = Container::getInstance()->make('auth');

        return call_user_func($auth->userResolver(), $guard);
    }

    /**
     * Get the request metadata.
     *
     * @return null|array<string, mixed>
     */
    public function meta(): ?array
    {
        return $this->meta;
    }

    /**
     * Get the resource URI.
     */
    public function uri(): ?string
    {
        return $this->uri;
    }

    /**
     * Get the input responses received across rounds.
     *
     * @return array<array-key, mixed>
     */
    public function inputResponses(): array
    {
        return $this->inputResponses;
    }

    /**
     * Get the remembered handler state.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return $this->state;
    }

    /**
     * Share remembered state and elicitation sequence counters with another request instance.
     */
    public function shareStateWith(self $request): void
    {
        $this->state = &$request->state;
        $this->elicitations = &$request->elicitations;
    }

    /**
     * Compute and seal a JSON-serializable value across elicitation rounds.
     */
    public function remember(string $key, Closure $callback): mixed
    {
        if (! array_key_exists($key, $this->state)) {
            $value = $callback();

            foreach (is_array($value) ? Arr::flatten($value) : [$value] as $leaf) {
                if (! is_null($leaf) && ! is_scalar($leaf)) {
                    throw new InvalidArgumentException("The remembered [{$key}] value must be JSON serializable.");
                }
            }

            $this->state[$key] = $value;
        }

        return $this->state[$key];
    }

    /**
     * Request form input from the client or return its validated response.
     *
     * @param array<string, mixed>|Closure(JsonSchema): array<string, mixed> $schema
     */
    public function ask(string $message, Closure|array $schema, ?string $key = null): ElicitResponse
    {
        $requestedSchema = $schema instanceof Closure
            ? JsonSchemaFactory::object($schema)->toArray()
            : $schema;

        ElicitResponse::assertFormSchema($requestedSchema);

        $properties = (array) ($requestedSchema['properties'] ?? []);
        $required = (array) ($requestedSchema['required'] ?? []);

        $requestedSchema['type'] ??= 'object';
        $requestedSchema['properties'] = (object) $properties;

        $response = ElicitResponse::from($this->resolveInput([
            'method' => 'elicitation/create',
            'params' => [
                'mode' => 'form',
                'message' => $message,
                'requestedSchema' => $requestedSchema,
            ],
        ], $key));

        return $response->accepted()
            ? new ElicitResponse(ElicitationAction::Accept, $response->validate(ElicitResponse::rulesFor($properties, $required)))
            : $response;
    }

    /**
     * Determine whether the client declared form elicitation support.
     */
    public function canAsk(): bool
    {
        return $this->clientSupports(ClientCapability::ElicitationForm);
    }

    /**
     * Determine whether the client declared support for the given capability.
     */
    public function clientSupports(ClientCapability|string $capability): bool
    {
        $capability = $capability instanceof ClientCapability ? $capability->value : $capability;
        $capabilities = $this->meta[MetaKey::CLIENT_CAPABILITIES->value] ?? [];

        if ($capability === ClientCapability::ElicitationForm->value && data_get($capabilities, ClientCapability::Elicitation->value) === []) {
            return true;
        }

        $declared = data_get($capabilities, $capability);

        return is_bool($declared) ? $declared : is_array($declared);
    }

    /**
     * Determine whether the client declared support for the given extension ID.
     */
    public function clientSupportsExtension(Extension|string $extension): bool
    {
        $id = $extension instanceof Extension ? $extension->value : $extension;
        $extensions = data_get($this->meta[MetaKey::CLIENT_CAPABILITIES->value] ?? [], 'extensions');

        return is_array($extensions) && is_array($extensions[$id] ?? null);
    }

    /**
     * Get the original JSON-RPC message.
     *
     * @internal
     */
    public function source(): ?string
    {
        return $this->source;
    }

    /**
     * Preserve the wire shapes when forwarding nested tool arguments.
     *
     * @internal
     */
    public function sourceForArguments(string $key): ?string
    {
        if ($this->source === null) {
            return null;
        }

        $this->decodedSource ??= json_decode($this->source, flags: JSON_THROW_ON_ERROR);

        return json_encode(['params' => ['arguments' => data_get($this->decodedSource, "params.arguments.{$key}")]], JSON_THROW_ON_ERROR);
    }

    /**
     * Determine whether the arguments or a nested value represent an object.
     */
    public function isObject(?string $key = null): bool
    {
        $value = $this->data($key);

        if ($value instanceof stdClass) {
            return true;
        }

        if (! is_array($value)) {
            return false;
        }

        // Missing arguments default to an empty map in toRequest(); only keyed empties consult the wire shape.
        if (($value === [] && ($key === null || $this->source === null)) || ! array_is_list($value)) {
            return true;
        }

        if ($this->source === null) {
            return false;
        }

        // Empty objects and numeric object properties lose their shape when decoded as arrays.
        $this->decodedSource ??= json_decode($this->source, flags: JSON_THROW_ON_ERROR);

        return data_get($this->decodedSource, $key === null ? 'params.arguments' : "params.arguments.{$key}") instanceof stdClass;
    }

    /**
     * Resolve an input response or suspend execution until the client supplies it.
     *
     * @param array{method: string, params: array<string, mixed>} $inputRequest
     * @return array<string, mixed>
     */
    protected function resolveInput(array $inputRequest, ?string $key): array
    {
        $key ??= hash('xxh128', json_encode([$inputRequest['method'], Arr::except($inputRequest['params'], 'message')], JSON_THROW_ON_ERROR) . $this->elicitations++);

        if (array_key_exists($key, $this->inputResponses)) {
            return $this->inputResponses[$key];
        }

        throw new InputRequiredException([$key => $inputRequest], $this->inputResponses, $this->state);
    }

    /**
     * Set the request arguments.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function setArguments(array $arguments): void
    {
        $this->arguments = $arguments;
    }

    /**
     * Set the request metadata.
     *
     * @param null|array<string, mixed> $meta
     */
    public function setMeta(?array $meta): void
    {
        $this->meta = $meta;
    }

    /**
     * Set the input responses received across rounds.
     *
     * @param array<array-key, mixed> $inputResponses
     */
    public function setInputResponses(array $inputResponses): void
    {
        $this->inputResponses = $inputResponses;
    }

    /**
     * Set the resource URI.
     */
    public function setUri(?string $uri): void
    {
        $this->uri = $uri;
    }

    /**
     * Set the original JSON-RPC message.
     *
     * @internal
     */
    public function setSource(?string $source): void
    {
        $this->source = $source;
        $this->decodedSource = null;
    }
}
