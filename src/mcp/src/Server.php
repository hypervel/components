<?php

declare(strict_types=1);

namespace Hypervel\Mcp;

use Generator;
use Hypervel\Container\Container;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Mcp\Enums\ErrorCode;
use Hypervel\Mcp\Enums\Extension;
use Hypervel\Mcp\Enums\MetaKey;
use Hypervel\Mcp\Enums\ProtocolVersion;
use Hypervel\Mcp\Exceptions\InputRequiredException;
use Hypervel\Mcp\Exceptions\JsonRpcException;
use Hypervel\Mcp\Schema\Icon;
use Hypervel\Mcp\Schema\Implementation;
use Hypervel\Mcp\Server\AppResource;
use Hypervel\Mcp\Server\Attributes\Cacheable;
use Hypervel\Mcp\Server\Concerns\HasIcons;
use Hypervel\Mcp\Server\Contracts\Method;
use Hypervel\Mcp\Server\Contracts\StreamsMessages;
use Hypervel\Mcp\Server\Contracts\Transport;
use Hypervel\Mcp\Server\Methods\CallTool;
use Hypervel\Mcp\Server\Methods\CompletionComplete;
use Hypervel\Mcp\Server\Methods\Concerns\ResolvesResources;
use Hypervel\Mcp\Server\Methods\Discover;
use Hypervel\Mcp\Server\Methods\GetPrompt;
use Hypervel\Mcp\Server\Methods\GetSkill;
use Hypervel\Mcp\Server\Methods\Initialize;
use Hypervel\Mcp\Server\Methods\Listen;
use Hypervel\Mcp\Server\Methods\ListPrompts;
use Hypervel\Mcp\Server\Methods\ListResources;
use Hypervel\Mcp\Server\Methods\ListResourceTemplates;
use Hypervel\Mcp\Server\Methods\ListSkills;
use Hypervel\Mcp\Server\Methods\ListTools;
use Hypervel\Mcp\Server\Methods\Ping;
use Hypervel\Mcp\Server\Methods\ReadResource;
use Hypervel\Mcp\Server\Prompt;
use Hypervel\Mcp\Server\RequestContext;
use Hypervel\Mcp\Server\Resource as McpResource;
use Hypervel\Mcp\Server\ServerContext;
use Hypervel\Mcp\Server\Skill;
use Hypervel\Mcp\Server\Testing\PendingTestResponse;
use Hypervel\Mcp\Server\Testing\TestListResponse;
use Hypervel\Mcp\Server\Testing\TestResponse;
use Hypervel\Mcp\Server\Tool;
use Hypervel\Mcp\Server\Transport\HttpTransport;
use Hypervel\Mcp\Transport\JsonRpcNotification;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Hypervel\Mcp\Transport\JsonRpcResponse;
use Hypervel\Support\Arr;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Throwable;
use Traversable;

use function array_is_list;
use function array_key_exists;
use function explode;
use function in_array;
use function is_array;
use function is_iterable;
use function is_subclass_of;
use function json_decode;
use function json_last_error;
use function str_contains;
use function strspn;

/**
 * @mixin PendingTestResponse
 */
abstract class Server
{
    use HasIcons;
    use ResolvesResources;

    /**
     * The server properties that replace Laravel's configuration attributes.
     */
    protected const array UNSUPPORTED_ATTRIBUTES = [
        'Hypervel\Mcp\Server\Attributes\Name' => '$name property',
        'Hypervel\Mcp\Server\Attributes\Version' => '$version property',
        'Hypervel\Mcp\Server\Attributes\Instructions' => '$instructions property',
    ];

    public const string CAPABILITY_TOOLS = 'tools';

    public const string CAPABILITY_RESOURCES = 'resources';

    public const string CAPABILITY_PROMPTS = 'prompts';

    public const string CAPABILITY_COMPLETIONS = 'completions';

    public const array CACHEABLE_METHODS = [
        'server/discover',
        'tools/list',
        'prompts/list',
        'resources/list',
        'resources/templates/list',
        'resources/read',
        'skills/list',
        'skills/get',
    ];

    protected string $name = 'Hypervel MCP Server';

    protected string $version = '0.0.1';

    protected string $instructions = <<<'MARKDOWN'
        This MCP server lets AI agents interact with our Hypervel application.
    MARKDOWN;

    /**
     * @var array<int, string>
     */
    protected array $supportedProtocolVersion = [];

    /**
     * @var array<int, Extension>
     */
    protected array $extensions = [];

    /**
     * @var array<string, array<string, bool>|stdClass|string>
     */
    protected array $capabilities = [
        self::CAPABILITY_TOOLS => [
            'listChanged' => false,
        ],
        self::CAPABILITY_RESOURCES => [
            'listChanged' => false,
        ],
        self::CAPABILITY_PROMPTS => [
            'listChanged' => false,
        ],
    ];

    /**
     * @var array<int|string, array<int, class-string<Tool>|Tool>|class-string<Tool>|Tool>
     */
    protected array $tools = [];

    /**
     * @var array<int, class-string<McpResource>|McpResource>
     */
    protected array $resources = [];

    /**
     * @var array<int, class-string<Prompt>|Prompt>
     */
    protected array $prompts = [];

    /**
     * @var array<int, class-string<Skill>|Skill|string>
     */
    protected array $skills = [];

    public int $maxPaginationLength = 50;

    public int $defaultPaginationLength = 15;

    /**
     * @var array<string, class-string<Method>>
     */
    protected array $methods = [
        'tools/list' => ListTools::class,
        'tools/call' => CallTool::class,
        'resources/list' => ListResources::class,
        'resources/read' => ReadResource::class,
        'resources/templates/list' => ListResourceTemplates::class,
        'prompts/list' => ListPrompts::class,
        'prompts/get' => GetPrompt::class,
        'completion/complete' => CompletionComplete::class,
        'server/discover' => Discover::class,
        'initialize' => Initialize::class,
        'ping' => Ping::class,
        'subscriptions/listen' => Listen::class,
    ];

    /**
     * Create a server for the given transport.
     */
    public function __construct(
        protected Transport $transport,
    ) {
    }

    /**
     * Add or modify a server capability.
     *
     * Using dot notation like "feature.enabled" will create a nested capability array.
     * Passing a single key like "anotherFeature" will register an empty object capability.
     */
    public function addCapability(string $key, bool $value = true): void
    {
        if (str_contains($key, '.')) {
            [$root, $child] = explode('.', $key, 2);
            $existing = $this->capabilities[$root] ?? [];

            if (! is_array($existing)) {
                $existing = [];
            }

            $existing[$child] = $value;
            $this->capabilities[$root] = $existing;

            return;
        }

        // Represent empty capability as an object when JSON encoded
        $this->capabilities[$key] = (object) [];
    }

    /**
     * Register a custom JSON-RPC method handler.
     *
     * @param class-string<Method> $handler
     */
    public function addMethod(string $method, string $handler): void
    {
        $this->methods[$method] = $handler;
    }

    /**
     * Boot the server and register its incoming message handler.
     */
    public function start(): void
    {
        $this->boot();
        $this->detectUiCapability();
        $this->detectSkillsCapability();

        $this->transport->onReceive($this->handle(...));
    }

    /**
     * Bootstrap the server.
     */
    protected function boot(): void
    {
    }

    /**
     * Handle an incoming JSON-RPC message.
     */
    public function handle(string $rawMessage): void
    {
        $context = $this->createContext();
        $requestId = null;

        try {
            $jsonRequest = json_decode($rawMessage, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new JsonRpcException('Parse error: Invalid JSON was received by the server.', ErrorCode::PARSE_ERROR->value);
            }

            // JSON objects and arrays both decode to PHP arrays, so the first character identifies an object.
            if ($rawMessage[strspn($rawMessage, " \t\n\r")] !== '{') {
                throw new JsonRpcException('Invalid Request: The request must be a JSON object.', ErrorCode::INVALID_REQUEST->value);
            }

            $request = array_key_exists('id', $jsonRequest)
                ? JsonRpcRequest::from($jsonRequest)
                : JsonRpcNotification::from($jsonRequest);

            if ($request instanceof JsonRpcNotification) {
                return;
            }

            $requestId = $request->id;
            $request->source = $rawMessage;

            if (! $request->isLegacy()) {
                $this->validateProtocolMeta($request, $context);
            }

            if (! $this->implementsMethod($request)) {
                throw new JsonRpcException(
                    "The method [{$request->method}] was not found.",
                    ErrorCode::METHOD_NOT_FOUND->value,
                    $request->id,
                );
            }

            $this->handleMessage($request, $context);
        } catch (Throwable $exception) {
            $this->sendException($exception, $context, $requestId);
        }
    }

    /**
     * Send a terminal failure from eager or streamed request handling.
     */
    protected function sendException(Throwable $exception, ServerContext $context, int|string|null $requestId): void
    {
        if (Coroutine::causedByCancellation($exception)) {
            throw $exception;
        }

        if ($exception instanceof JsonRpcException) {
            $response = $exception->toJsonRpcResponse();

            // The exception may omit the request ID, which the client needs to match the error.
            if ($requestId !== null) {
                $response->content['id'] ??= $requestId;
            }
        } else {
            report($exception);

            if (Container::getInstance()->make(Repository::class)->boolean('app.debug')) {
                throw $exception;
            }

            $response = JsonRpcResponse::error(
                $requestId,
                ErrorCode::INTERNAL_ERROR->value,
                'Something went wrong while processing the request.',
            );
        }

        $this->send($response, $context);
    }

    /**
     * Create the context for one incoming message.
     */
    public function createContext(): ServerContext
    {
        self::ensureSupportedAttributes(static::UNSUPPORTED_ATTRIBUTES);

        return new ServerContext(
            supportedProtocolVersions: $this->supportedProtocolVersion ?: ProtocolVersion::serverSupported(),
            serverCapabilities: $this->resolvedCapabilities(),
            implementation: new Implementation(
                name: $this->name,
                version: $this->version,
                icons: $this->resolvedIcons(),
            ),
            instructions: $this->instructions,
            maxPaginationLength: $this->maxPaginationLength,
            defaultPaginationLength: $this->defaultPaginationLength,
            tools: $this->tools,
            resources: $this->resources,
            prompts: $this->prompts,
            headers: $this->transport instanceof HttpTransport ? $this->transport->headers() : null,
            skills: $this->skills,
        );
    }

    /**
     * Return the server's icons.
     *
     * @return list<Icon>
     */
    protected function icons(): array
    {
        return [];
    }

    /**
     * Validate the protocol metadata on a modern request.
     *
     * @throws JsonRpcException
     */
    protected function validateProtocolMeta(JsonRpcRequest $request, ServerContext $context): void
    {
        $meta = $request->meta() ?? [];

        $expected = [
            MetaKey::PROTOCOL_VERSION->value => 'is_string',
            MetaKey::CLIENT_CAPABILITIES->value => fn (mixed $value): bool => is_array($value) && ($value === [] || ! array_is_list($value)),
        ];

        foreach ($expected as $metaKey => $isValid) {
            if (! array_key_exists($metaKey, $meta) || ! $isValid($meta[$metaKey])) {
                throw new JsonRpcException(
                    "Invalid params: The request [_meta] is missing the required [{$metaKey}] member.",
                    ErrorCode::INVALID_PARAMS->value,
                    $request->id,
                );
            }
        }

        $requestedVersion = $meta[MetaKey::PROTOCOL_VERSION->value];

        if (! in_array($requestedVersion, $context->supportedProtocolVersions, true)) {
            throw new JsonRpcException(
                'Unsupported protocol version',
                ErrorCode::UNSUPPORTED_PROTOCOL_VERSION->value,
                $request->id,
                [
                    'supported' => $context->supportedProtocolVersions,
                    'requested' => $requestedVersion,
                ],
            );
        }
    }

    /**
     * Determine whether the server implements the requested method.
     */
    protected function implementsMethod(JsonRpcRequest $request): bool
    {
        if (! isset($this->methods[$request->method])) {
            return false;
        }

        // Unlike upstream, this checks the method name rather than its handler class. The stateless
        // protocol removed initialize and ping by name, even when the application replaces their handlers.
        return $request->isLegacy() || ! in_array($request->method, ['initialize', 'ping'], true);
    }

    /**
     * Invoke the method and deliver its eager or streamed response.
     *
     * @throws JsonRpcException
     */
    protected function handleMessage(JsonRpcRequest $request, ServerContext $context): void
    {
        $response = $this->runMethodHandle($request, $context);

        if (! is_iterable($response)) {
            $this->send($response, $context, $request);

            return;
        }

        $producer = fn (): Generator => $this->streamResponses($response, $request, $context);

        if ($this->transport instanceof StreamsMessages) {
            $this->transport->streamMessages($producer, ! $request->isLegacy());

            return;
        }

        $this->transport->stream(static function () use ($producer): void {
            foreach ($producer() as $message) {
                // Custom transports keep receiving messages through send().
            }
        });
    }

    /**
     * Produce responses through the existing send extension point.
     *
     * @param iterable<JsonRpcResponse> $response
     * @return Generator<int, null>
     */
    protected function streamResponses(iterable $response, JsonRpcRequest $request, ServerContext $context): Generator
    {
        try {
            foreach ($response as $message) {
                $this->send($message, $context, $request);
                yield;
            }
        } catch (Throwable $exception) {
            $this->sendException($exception, $context, $request->id);
            yield;
        }
    }

    /**
     * Add result metadata and send the response through the transport.
     */
    protected function send(JsonRpcResponse $response, ServerContext $context, ?JsonRpcRequest $request = null): void
    {
        if ($request instanceof JsonRpcRequest && ! $request->isLegacy() && array_key_exists('result', $response->content)) {
            $result = (array) $response->content['result'];
            $result['_meta'][MetaKey::SERVER_INFO->value] = $context->implementation->toArray();

            $resultType = $result['resultType'] ?? 'complete';

            $response->content['result'] = [
                'resultType' => $resultType,
                ...$resultType === 'complete' ? $this->resolveCacheHints($request, $context) : [],
                ...$result,
            ];
        }

        // A method may return an error without the request ID, which the client needs to match the error.
        if ($request instanceof JsonRpcRequest && array_key_exists('error', $response->content)) {
            $response->content['id'] ??= $request->id;
        }

        try {
            $message = $response->toJson();
        } catch (JsonException $jsonException) {
            report($jsonException);

            // Dropping an unencodable notification lets a streamed request still deliver its result.
            if (array_key_exists('method', $response->content)) {
                return;
            }

            $message = JsonRpcResponse::error(
                $response->content['id'] ?? null,
                ErrorCode::INTERNAL_ERROR->value,
                Container::getInstance()->make(Repository::class)->boolean('app.debug')
                    ? $jsonException->getMessage()
                    : 'Something went wrong while processing the request.',
            )->toJson();
        }

        $this->transport->send($message);
    }

    /**
     * Return method-specific cache hints.
     *
     * @return array<string, Cacheable>
     */
    protected function cacheHints(): array
    {
        return [];
    }

    /**
     * Resolve the cache hints for a successful result.
     *
     * @return array<string, int|string>
     */
    protected function resolveCacheHints(JsonRpcRequest $request, ServerContext $context): array
    {
        if (! in_array($request->method, self::CACHEABLE_METHODS, true)) {
            return [];
        }

        if (isset($request->params['inputResponses']) || isset($request->params['requestState'])) {
            return [];
        }

        $cacheable = $this->resourceCacheable($request, $context)
            ?? $this->cacheHints()[$request->method]
            ?? $this->resolveAttribute(Cacheable::class)
            ?? new Cacheable;

        return $cacheable->toArray();
    }

    /**
     * Resolve cache hints from the resource selected for this message.
     */
    protected function resourceCacheable(JsonRpcRequest $request, ServerContext $context): ?Cacheable
    {
        if ($request->method !== 'resources/read') {
            return null;
        }

        $resource = $context->resolvedResource;
        $resourceRequest = $context->resolvedResourceRequest;

        if ($resource !== null && $resourceRequest !== null && $resourceRequest->uri() === $request->get('uri')) {
            return RequestContext::run($resourceRequest, fn (): ?Cacheable => $resource->cacheable());
        }

        try {
            return $this->resolveResource($request->get('uri'), $context)->cacheable();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Invoke a method under its request context.
     *
     * @return iterable<JsonRpcResponse>|JsonRpcResponse
     *
     * @throws JsonRpcException
     */
    protected function runMethodHandle(JsonRpcRequest $request, ServerContext $context): iterable|JsonRpcResponse
    {
        $container = Container::getInstance();

        /** @var Method $methodClass */
        $methodClass = $container->make(
            $this->methods[$request->method],
        );

        $invocationRequest = $request->forServer(static::class)->toRequest();

        /** @var iterable<JsonRpcResponse>|JsonRpcResponse $response */
        $response = RequestContext::run($invocationRequest, function () use ($methodClass, $request, $context, $invocationRequest): iterable|JsonRpcResponse {
            try {
                return $methodClass->handle($request, $context);
            } catch (InputRequiredException $inputRequiredException) {
                return $inputRequiredException->toJsonRpcResponse($request, $invocationRequest);
            }
        });

        if (! $response instanceof Traversable) {
            return $response;
        }

        return (static function () use ($response, $request, $invocationRequest): Generator {
            try {
                yield from $response;
            } catch (InputRequiredException $inputRequiredException) {
                yield $inputRequiredException->toJsonRpcResponse($request, $invocationRequest);
            }
        })();
    }

    /**
     * Resolve the advertised server capabilities and extensions.
     *
     * @return array<string, mixed>
     */
    protected function resolvedCapabilities(): array
    {
        $extensions = Arr::mapWithKeys(
            $this->extensions,
            fn (Extension $extension): array => [$extension->value => (object) []],
        );

        return $extensions === []
            ? $this->capabilities
            : [...$this->capabilities, 'extensions' => $extensions];
    }

    /**
     * Enable the UI extension when an App resource is registered.
     */
    protected function detectUiCapability(): void
    {
        if (collect($this->resources)->contains(fn (McpResource|string $resource): bool => is_subclass_of($resource, AppResource::class))) {
            $this->extensions[] = Extension::Ui;
        }
    }

    /**
     * Enable the Skills extension and methods when skills are registered.
     */
    protected function detectSkillsCapability(): void
    {
        if ($this->skills === []) {
            return;
        }

        $this->extensions[] = Extension::Skills;
        $this->capabilities[self::CAPABILITY_RESOURCES] ??= (object) [];
        $this->methods['skills/list'] ??= ListSkills::class;
        $this->methods['skills/get'] ??= GetSkill::class;
    }

    /**
     * Start a server test invocation.
     *
     * @param array<array-key, mixed> $arguments
     */
    public static function __callStatic(string $name, array $arguments): PendingTestResponse|TestResponse|TestListResponse
    {
        $pendingTestResponse = new PendingTestResponse(
            Container::getInstance(),
            static::class,
        );

        return $pendingTestResponse->{$name}(...$arguments);
    }
}
