<?php

declare(strict_types=1);

namespace Hypervel\Tests\Mcp\Feature\ElicitationTest;

use Generator;
use Hypervel\Auth\GenericUser;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\Mcp\Enums\ClientCapability;
use Hypervel\Mcp\Enums\ElicitationAction;
use Hypervel\Mcp\Enums\ErrorCode;
use Hypervel\Mcp\Enums\MetaKey;
use Hypervel\Mcp\Enums\ProtocolVersion;
use Hypervel\Mcp\Exceptions\InputRequiredException;
use Hypervel\Mcp\Exceptions\JsonRpcException;
use Hypervel\Mcp\Request;
use Hypervel\Mcp\Response;
use Hypervel\Mcp\Server;
use Hypervel\Mcp\Server\Contracts\Method;
use Hypervel\Mcp\Server\Elicitations\ElicitResponse;
use Hypervel\Mcp\Server\Prompt;
use Hypervel\Mcp\Server\Resource;
use Hypervel\Mcp\Server\ServerContext;
use Hypervel\Mcp\Server\Tool;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Hypervel\Mcp\Transport\JsonRpcResponse;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\Mcp\Fixtures\ArrayTransport;
use Hypervel\Tests\Mcp\Fixtures\ExampleServer;
use Hypervel\Tests\Mcp\TestCase;
use Hypervel\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Swoole\Coroutine\CanceledException;

use function array_column;
use function array_key_first;
use function Hypervel\Coroutine\parallel;
use function implode;
use function json_decode;
use function json_encode;
use function usleep;

class ElicitationServer extends Server
{
    protected array $tools = [
        ElicitationTool::class,
        StreamingElicitationTool::class,
        MultiRoundElicitationTool::class,
        SimultaneousInputsTool::class,
        RememberingTool::class,
        SharedStateTool::class,
        SamplingTool::class,
        RootsTool::class,
        SamplingWithToolsTool::class,
        TwoInstanceElicitationTool::class,
        UnserializableStateTool::class,
        EnumElicitationTool::class,
        AskThenRootsTool::class,
        ContentElicitationTool::class,
        NumericKeyInputsTool::class,
        ConcurrentRememberingTool::class,
        EmbeddedElicitationResourceTool::class,
    ];

    protected array $prompts = [ElicitationPrompt::class];

    protected array $resources = [ElicitationResource::class];
}

class ElicitationTool extends Tool
{
    /**
     * Request a GitHub username via form elicitation.
     */
    public function handle(Request $request): Response
    {
        $response = $request->ask('Your GitHub username', fn (JsonSchema $schema): array => [
            'name' => $schema->string()->required(),
        ]);

        if ($response->declined()) {
            return Response::error('Declined');
        }

        if ($response->cancelled()) {
            return Response::error('Cancelled');
        }

        return Response::text("Hi {$response['name']}");
    }
}

class StreamingElicitationTool extends Tool
{
    /**
     * Request a release selection inside a streaming generator.
     */
    public function handle(Request $request): Generator
    {
        $response = $request->ask('Choose a release', [
            'type' => 'object',
            'properties' => ['release' => ['type' => 'string']],
            'required' => ['release'],
        ]);

        yield Response::text("Release {$response['release']}");
    }
}

class MultiRoundElicitationTool extends Tool
{
    /**
     * Request two values across consecutive rounds.
     */
    public function handle(Request $request): Response
    {
        $schema = fn (JsonSchema $schema): array => ['value' => $schema->string()->required()];

        $first = $request->ask('First value', $schema, 'first');
        $second = $request->ask('Second value', $schema, 'second');

        return Response::text("{$first['value']} then {$second['value']}");
    }
}

class ElicitationPrompt extends Prompt
{
    /**
     * Request a topic inside a prompt handler.
     */
    public function handle(Request $request): Response
    {
        $response = $request->ask('Pick a topic', [
            'type' => 'object',
            'properties' => ['topic' => ['type' => 'string']],
        ]);

        return Response::text("Explain {$response['topic']}");
    }
}

class ElicitationResource extends Resource
{
    /**
     * Request a locale inside a resource handler.
     */
    public function handle(Request $request): Response
    {
        $response = $request->ask('Pick a locale', [
            'type' => 'object',
            'properties' => ['locale' => ['type' => 'string']],
        ]);

        return Response::text("Locale {$response['locale']}");
    }
}

class SimultaneousInputsTool extends Tool
{
    /**
     * Request two simultaneous form elicitations.
     */
    public function handle(Request $request): Response
    {
        $responses = $request->inputResponses();

        if (! isset($responses['first'], $responses['second'])) {
            throw new InputRequiredException([
                'first' => ['method' => 'elicitation/create', 'params' => ['mode' => 'form', 'message' => 'First']],
                'second' => ['method' => 'elicitation/create', 'params' => ['mode' => 'form', 'message' => 'Second']],
            ], $responses);
        }

        return Response::text("{$responses['first']['content']['value']} and {$responses['second']['content']['value']}");
    }
}

class RememberingTool extends Tool
{
    public static int $sideEffects = 0;

    /**
     * Remember a side effect across confirmation rounds.
     */
    public function handle(Request $request): Response
    {
        $order = $request->remember('order', function (): string {
            ++static::$sideEffects;

            return 'order-' . static::$sideEffects;
        });

        $confirm = $request->ask('Confirm the order', fn (JsonSchema $schema): array => [
            'ok' => $schema->boolean()->required(),
        ], 'confirm');

        return Response::text("{$order} confirmed: " . ($confirm['ok'] ? 'yes' : 'no'));
    }
}

class SharedStateTool extends Tool
{
    public static int $sideEffects = 0;

    /**
     * Remember state on one request instance and ask on a freshly resolved instance.
     */
    public function handle(Request $request): Response
    {
        $order = $request->remember('order', function (): string {
            ++static::$sideEffects;

            return 'order-' . static::$sideEffects;
        });

        $confirm = app(Request::class)->ask('Confirm the order', fn (JsonSchema $schema): array => [
            'ok' => $schema->boolean()->required(),
        ], 'confirm');

        return Response::text("{$order} confirmed: " . ($confirm['ok'] ? 'yes' : 'no'));
    }
}

class SamplingTool extends Tool
{
    /**
     * Request a client sampling turn.
     */
    public function handle(Request $request): Response
    {
        $completion = $request->inputResponses()['completion'] ?? throw new InputRequiredException([
            'completion' => ['method' => 'sampling/createMessage', 'params' => [
                'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Say hello.']]],
                'systemPrompt' => 'Be terse.',
                'maxTokens' => 100,
            ]],
        ], $request->inputResponses());

        return Response::text('Model said: ' . $completion['content']['text']);
    }
}

class RootsTool extends Tool
{
    /**
     * Request the client's roots list.
     */
    public function handle(Request $request): Response
    {
        $roots = $request->inputResponses()['roots'] ?? throw new InputRequiredException([
            'roots' => ['method' => 'roots/list', 'params' => []],
        ], $request->inputResponses());

        return Response::text('Roots: ' . implode(', ', array_column($roots['roots'], 'uri')));
    }
}

class SamplingWithToolsTool extends Tool
{
    /**
     * Request a tool-enabled sampling turn.
     */
    public function handle(Request $request): Response
    {
        $completion = $request->inputResponses()['completion'] ?? throw new InputRequiredException([
            'completion' => ['method' => 'sampling/createMessage', 'params' => [
                'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Check the weather.']]],
                'maxTokens' => 100,
                'tools' => [['name' => 'get_weather', 'inputSchema' => ['type' => 'object']]],
                'toolChoice' => ['mode' => 'auto'],
            ]],
        ], $request->inputResponses());

        return Response::text('Model said: ' . $completion['content']['text']);
    }
}

class TwoInstanceElicitationTool extends Tool
{
    /**
     * Ask the same question across two resolved request instances in one round.
     */
    public function handle(Request $request): Response
    {
        $schema = fn (JsonSchema $schema): array => ['value' => $schema->string()->required()];

        $first = $request->ask('Same question', $schema);
        $second = app(Request::class)->ask('Same question', $schema);

        return Response::text("{$first['value']} then {$second['value']}");
    }
}

class UnserializableStateTool extends Tool
{
    /**
     * Attempt to remember a closure value.
     */
    public function handle(Request $request): Response
    {
        $request->remember('formatter', fn (): array => ['nested' => ['callback' => fn (string $value): string => $value]]);

        return Response::text('never reached');
    }
}

class EnumElicitationTool extends Tool
{
    /**
     * Request enum-constrained form values.
     */
    public function handle(Request $request): Response
    {
        $response = $request->ask('Pick your colours', [
            'type' => 'object',
            'properties' => [
                'colour' => ['type' => 'string', 'enum' => ['red', 'green']],
                'shade' => ['type' => 'string', 'oneOf' => [
                    ['const' => '#fff', 'title' => 'Light'],
                    ['const' => '#000', 'title' => 'Dark'],
                ]],
                'tags' => ['type' => 'array', 'items' => ['enum' => ['a', 'b']]],
            ],
            'required' => ['colour'],
        ], 'colours');

        return Response::text("{$response['colour']} {$response['shade']}");
    }
}

class AskThenRootsTool extends Tool
{
    public static int $rememberCalls = 0;

    /**
     * Elicit a name, remember a value, then throw directly for client roots.
     */
    public function handle(Request $request): Response
    {
        $name = $request->ask('Your name', fn (JsonSchema $schema): array => [
            'name' => $schema->string()->required(),
        ], 'name');

        $token = $request->remember('token', function (): string {
            ++self::$rememberCalls;

            return 'tok-' . self::$rememberCalls;
        });

        $roots = $request->inputResponses()['roots'] ?? throw new InputRequiredException([
            'roots' => ['method' => 'roots/list', 'params' => []],
        ]);

        return Response::text("{$name['name']} ({$token}): " . implode(', ', array_column($roots['roots'], 'uri')));
    }
}

class EmbeddedElicitationResourceTool extends Tool
{
    /**
     * Embed a resource that requests client input while keeping tool arguments separate.
     */
    public function handle(Request $request): Response
    {
        return Response::embeddedResource(ElicitationResource::class);
    }
}

class ContentElicitationTool extends Tool
{
    /**
     * Return JSON-encoded accepted elicitation content.
     */
    public function handle(Request $request): Response
    {
        $response = $request->ask('Your name', fn (JsonSchema $schema): array => [
            'name' => $schema->string()->required(),
        ]);

        return Response::text((string) json_encode($response->content()));
    }
}

class NumericKeyInputsTool extends Tool
{
    /**
     * Request inputs keyed with numeric identifiers including zero.
     */
    public function handle(Request $request): Response
    {
        $responses = $request->inputResponses();

        if (! isset($responses['0'], $responses['9'])) {
            throw new InputRequiredException([
                '0' => ['method' => 'elicitation/create', 'params' => ['mode' => 'form', 'message' => 'Zero']],
                '9' => ['method' => 'elicitation/create', 'params' => ['mode' => 'form', 'message' => 'Nine']],
            ], $responses);
        }

        return Response::text("{$responses['0']['content']['value']} and {$responses['9']['content']['value']}");
    }
}

class ConcurrentRememberingTool extends Tool
{
    /**
     * Remember coroutine-local state across an interleaved suspension point.
     */
    public function handle(Request $request): Response
    {
        $label = (string) $request->get('label');
        $remembered = $request->remember('label', static fn (): string => $label);

        usleep(5000);

        $confirm = app(Request::class)->ask('Confirm', fn (JsonSchema $schema): array => [
            'ok' => $schema->boolean()->required(),
        ], 'confirm');

        return Response::text("{$remembered}:" . ($confirm['ok'] ? 'yes' : 'no'));
    }
}

/**
 * Return client capabilities enabling elicitation, sampling, and roots.
 *
 * @return array<string, mixed>
 */
function inputCapabilities(): array
{
    return ['elicitation' => ['form' => []], 'sampling' => [], 'roots' => []];
}

/**
 * Return modern protocol metadata with the given elicitation capability.
 *
 * @param array<string, mixed> $elicitation
 * @return array<string, mixed>
 */
function elicitationMeta(array $elicitation = ['form' => []]): array
{
    return [
        MetaKey::PROTOCOL_VERSION->value => ProtocolVersion::LATEST->value,
        MetaKey::CLIENT_CAPABILITIES->value => ['elicitation' => $elicitation],
    ];
}

class LazyInputCallToolMethod implements Method
{
    /**
     * Yield a notification, remember request state, and request confirmation lazily.
     *
     * @return Generator<JsonRpcResponse>
     */
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator
    {
        yield JsonRpcResponse::notification('stream/step', ['phase' => 1]);

        $mcpRequest = app(Request::class);
        $firstId = $mcpRequest->remember('first_id', static fn (): int|string => $request->id);
        $confirm = $mcpRequest->ask('Confirm?', fn (JsonSchema $schema): array => [
            'ok' => $schema->boolean()->required(),
        ], 'confirm');

        yield JsonRpcResponse::result($request->id, [
            'content' => [['type' => 'text', 'text' => "{$firstId}:" . ($confirm['ok'] ? 'yes' : 'no')]],
            'isError' => false,
        ]);
    }
}

class ElicitationTest extends TestCase
{
    public function testElicitsAndAcceptsFormInput(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(ElicitationTool::class)
            ->assertInputRequired()
            ->assertElicits('Your GitHub username')
            ->respond(['name' => 'octocat'])
            ->assertSee('Hi octocat')
            ->assertOk();
    }

    #[DataProvider('unacceptedActions')]
    public function testExposesDeclinedAndCancelledFormInput(string $action, string $message): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(ElicitationTool::class)
            ->respond([], $action)
            ->assertHasErrors([$message]);
    }

    /**
     * Supply unaccepted elicitation actions.
     */
    public static function unacceptedActions(): array
    {
        return [
            ['decline', 'Declined'],
            ['cancel', 'Cancelled'],
        ];
    }

    public function testKeepsEarlierAnswersAcrossElicitationRounds(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(MultiRoundElicitationTool::class)
            ->assertElicits('First value')
            ->respond(['value' => 'one'])
            ->assertElicits('Second value')
            ->respond(['value' => 'two'])
            ->assertSee('one then two');
    }

    public function testRoundTripsAndIntegrityChecksTheRequestState(): void
    {
        $request = fn (string $name, string $requestState): JsonRpcRequest => JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => $name,
                'arguments' => [],
                'requestState' => $requestState,
            ],
        ]);

        $issued = (new JsonRpcRequest(id: 1, method: 'tools/call', params: ['name' => 'multi-round-elicitation-tool']))
            ->encodeRequestState(['first' => ['action' => 'accept']]);

        $this->assertSame(
            ['first' => ['action' => 'accept']],
            $request('multi-round-elicitation-tool', $issued)->toRequest()->inputResponses(),
        );

        try {
            $request('multi-round-elicitation-tool', 'tampered')->toRequest();
            $this->fail('Expected tampered requestState to throw.');
        } catch (JsonRpcException $exception) {
            $this->assertStringContainsString('failed integrity verification', $exception->getMessage());
        }

        try {
            $request('elicitation-tool', $issued)->toRequest();
            $this->fail('Expected mismatched requestState to throw.');
        } catch (JsonRpcException $exception) {
            $this->assertStringContainsString('issued for a different request', $exception->getMessage());
        }

        Date::setTestNow(Date::now()->addHours(2));

        try {
            $request('multi-round-elicitation-tool', $issued)->toRequest();
            $this->fail('Expected expired requestState to throw.');
        } catch (JsonRpcException $exception) {
            $this->assertStringContainsString('has expired', $exception->getMessage());
        } finally {
            Date::setTestNow();
        }
    }

    public function testSupportsElicitationFromGenerators(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(StreamingElicitationTool::class)
            ->assertInputRequired()
            ->respond(['release' => 'v2.0.0'])
            ->assertSee('Release v2.0.0');
    }

    public function testSupportsElicitationFromPromptsAndResources(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->prompt(ElicitationPrompt::class)
            ->assertInputRequired()
            ->respond(['topic' => 'MRTR'])
            ->assertSee('Explain MRTR');

        ElicitationServer::withClientCapabilities(inputCapabilities())->resource(ElicitationResource::class)
            ->assertInputRequired()
            ->respond(['locale' => 'en'])
            ->assertSee('Locale en');

        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(EmbeddedElicitationResourceTool::class, ['locale' => 'ignored-arg'])
            ->assertInputRequired()
            ->respond(['locale' => 'fr'])
            ->assertSee('Locale fr');
    }

    public function testKeysDefaultElicitationsPerCallAndStablyAcrossReplays(): void
    {
        $schema = fn (JsonSchema $schema): array => ['name' => $schema->string()->required()];
        $keyFor = function (Request $request, ?string $key = null) use ($schema): string {
            try {
                $request->ask('Name', $schema, $key);
            } catch (InputRequiredException $inputRequiredException) {
                return (string) array_key_first($inputRequiredException->inputRequests());
            }

            throw new RuntimeException('The request did not require input.');
        };

        $shared = new Request(meta: elicitationMeta());

        $this->assertSame($keyFor(new Request(meta: elicitationMeta())), $keyFor(new Request(meta: elicitationMeta())));
        $this->assertNotSame($keyFor($shared), $keyFor($shared));
        $this->assertSame('name', $keyFor(new Request(meta: elicitationMeta()), 'name'));
    }

    public function testMatchesNumericElicitationKeysTheClientEchoesBack(): void
    {
        $request = JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'elicitation-tool',
                'arguments' => [],
                '_meta' => elicitationMeta(),
                'requestState' => (new JsonRpcRequest(id: 1, method: 'tools/call', params: ['name' => 'elicitation-tool']))
                    ->encodeRequestState(['7' => ['action' => 'accept', 'content' => ['value' => 'kept']]], [], ['9' => 'elicitation/create']),
                'inputResponses' => json_decode('{"9":{"action":"accept","content":{"value":"fresh"}}}', true),
            ],
        ])->toRequest();

        $schema = ['type' => 'object', 'properties' => ['value' => ['type' => 'string']]];

        $this->assertArrayHasKey('7', $request->inputResponses());
        $this->assertArrayHasKey('9', $request->inputResponses());
        $this->assertSame('fresh', $request->ask('Pick', $schema, '9')->get('value'));
        $this->assertSame('kept', $request->ask('Pick', $schema, '7')->get('value'));
    }

    public function testGatesFormElicitationByClientCapability(): void
    {
        $legacy = new Request(meta: elicitationMeta([]));
        $unsupported = new Request;

        $this->assertTrue($legacy->clientSupports('elicitation'));
        $this->assertTrue($legacy->clientSupports(ClientCapability::Elicitation));
        $this->assertTrue($legacy->clientSupports(ClientCapability::ElicitationForm));
        $this->assertFalse($legacy->clientSupports(ClientCapability::ElicitationUrl));
        $this->assertTrue($legacy->canAsk());
        $this->assertFalse($unsupported->canAsk());
        $this->assertFalse((new Request(meta: elicitationMeta(['url' => []])))->canAsk());
    }

    #[DataProvider('missingCapabilityCases')]
    public function testReportsAMissingClientCapabilityAsAProtocolError(string $tool, array $capabilities, array $required): void
    {
        ElicitationServer::withClientCapabilities($capabilities)
            ->tool($tool)
            ->assertErrorCode(
                ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY->value,
                ['requiredCapabilities' => $required],
            )
            ->assertHasErrors(['The client did not declare the capabilities this request requires.']);
    }

    /**
     * Supply missing client capability scenarios.
     */
    public static function missingCapabilityCases(): array
    {
        return [
            'elicitation' => [ElicitationTool::class, [], ['elicitation' => ['form' => (object) []]]],
            'form only declared as url' => [ElicitationTool::class, ['elicitation' => ['url' => []]], ['elicitation' => ['form' => (object) []]]],
            'sampling' => [SamplingTool::class, [], ['sampling' => (object) []]],
            'roots' => [RootsTool::class, [], ['roots' => (object) []]],
            'tool enabled sampling' => [SamplingWithToolsTool::class, ['sampling' => []], ['sampling' => ['tools' => (object) []]]],
        ];
    }

    public function testRefusesInputRequestsFromLegacyClients(): void
    {
        $inputRequiredException = new InputRequiredException([
            'name' => ['method' => 'elicitation/create', 'params' => ['mode' => 'form', 'message' => 'Name', 'requestedSchema' => ['type' => 'object']]],
        ]);

        try {
            $inputRequiredException->toJsonRpcResponse(new JsonRpcRequest(id: 1, method: 'tools/call', params: ['name' => 'elicitation-tool']));
        } catch (JsonRpcException $jsonRpcException) {
            $this->assertSame(ErrorCode::INVALID_REQUEST->value, $jsonRpcException->getCode());
            $this->assertSame('This request requires additional input, which needs protocol version [2026-07-28] or later.', $jsonRpcException->getMessage());
            $this->assertNull($jsonRpcException->data());

            return;
        }

        $this->fail('Expected the input request to be refused.');
    }

    public function testAllowsToolEnabledSamplingOnceTheClientDeclaresIt(): void
    {
        ElicitationServer::withClientCapabilities(['sampling' => ['tools' => []]])
            ->tool(SamplingWithToolsTool::class)
            ->assertInputRequired();
    }

    public function testWrapsInputResponsesAndValidatesAcceptedContent(): void
    {
        $response = ElicitResponse::from([
            'action' => 'accept',
            'content' => ['email' => 'octocat@example.com'],
        ]);

        $this->assertSame(ElicitationAction::Accept, $response->action());
        $this->assertTrue($response->accepted());
        $this->assertFalse($response->declined());
        $this->assertFalse($response->cancelled());
        $this->assertSame('octocat@example.com', $response->get('email'));
        $this->assertSame('octocat@example.com', $response['email']);
        $this->assertSame(['email' => 'octocat@example.com'], $response->validate(['email' => 'required|email']));

        try {
            $response->validate(['email' => 'required|url']);
            $this->fail('Expected ValidationException for non-URL email.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $declined = ElicitResponse::from(['action' => 'decline']);

        try {
            $declined->get('email');
            $this->fail('Expected LogicException reading declined response.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('The elicitation was not accepted.', $exception->getMessage());
        }

        try {
            $declined->validate(['email' => 'required']);
            $this->fail('Expected LogicException validating declined response.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('The elicitation was not accepted.', $exception->getMessage());
        }

        $this->assertFalse(isset($declined['email']));

        try {
            $response['email'] = 'other@example.com';
            $this->fail('Expected LogicException mutating response.');
        } catch (LogicException $exception) {
            $this->assertSame('Elicitation responses are immutable.', $exception->getMessage());
        }

        try {
            unset($response['email']);
            $this->fail('Expected LogicException unsetting response.');
        } catch (LogicException $exception) {
            $this->assertSame('Elicitation responses are immutable.', $exception->getMessage());
        }
    }

    public function testAnswersEachSimultaneousInputRequestInTurn(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(SimultaneousInputsTool::class)
            ->assertInputRequired()
            ->respond(['value' => 'one'], key: 'first')
            ->assertInputRequired()
            ->respond(['value' => 'two'], key: 'second')
            ->assertSee('one and two');
    }

    public function testRejectsAMalformedInputResponseAtTheJsonRpcBoundary(): void
    {
        $request = JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'elicitation-tool',
                'arguments' => [],
                'inputResponses' => ['picked' => 'nope'],
            ],
        ]);

        $this->expectException(JsonRpcException::class);
        $this->expectExceptionMessage('Invalid params: The [inputResponses.picked] member must be an object.');

        $request->toRequest();
    }

    #[DataProvider('unusableActions')]
    public function testRejectsAnElicitationResponseWithAnUnusableAction(mixed $action, string $message): void
    {
        $this->expectException(JsonRpcException::class);
        $this->expectExceptionMessage($message);

        ElicitResponse::from(['action' => $action, 'content' => ['name' => 'octocat']]);
    }

    /**
     * Supply invalid elicitation response actions.
     */
    public static function unusableActions(): array
    {
        return [
            'unknown' => ['maybe', 'The elicitation response action [maybe] must be one of [accept, decline, cancel].'],
            'missing' => [null, 'The elicitation response action [null] must be one of [accept, decline, cancel].'],
            'wrong type' => [true, 'The elicitation response action [bool] must be one of [accept, decline, cancel].'],
        ];
    }

    public function testRejectsAcceptedContentThatIsNotAnObject(): void
    {
        try {
            ElicitResponse::from(['action' => 'accept', 'content' => 'octocat']);
            $this->fail('Expected non-object content to throw.');
        } catch (JsonRpcException $exception) {
            $this->assertStringContainsString('The elicitation response content must be an object.', $exception->getMessage());
        }

        $this->assertSame([], ElicitResponse::from(['action' => 'accept'])->content());
    }

    public function testSerializesAnEmptyRequestedSchemaPropertiesAsAnObject(): void
    {
        $request = new Request(meta: elicitationMeta());
        $inputRequests = [];

        try {
            $request->ask('Pick', ['type' => 'object', 'properties' => []]);
        } catch (InputRequiredException $inputRequiredException) {
            $inputRequests = $inputRequiredException->inputRequests();
        }

        $this->assertCount(1, $inputRequests);
        $this->assertStringContainsString(
            '"properties":{}',
            (string) json_encode($inputRequests[array_key_first($inputRequests)]['params']['requestedSchema']),
        );
    }

    public function testRunsASideEffectOnceAcrossElicitationRounds(): void
    {
        RememberingTool::$sideEffects = 0;

        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(RememberingTool::class)
            ->assertInputRequired()
            ->respond(['ok' => true])
            ->assertSee('order-1 confirmed: yes');

        $this->assertSame(1, RememberingTool::$sideEffects);
    }

    public function testSharesHandlerStateBetweenEveryRequestInstanceInARound(): void
    {
        SharedStateTool::$sideEffects = 0;

        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(SharedStateTool::class)
            ->assertInputRequired()
            ->respond(['ok' => true])
            ->assertSee('order-1 confirmed: yes');

        $this->assertSame(1, SharedStateTool::$sideEffects);
    }

    public function testSerializesNumericInputRequestKeysAsAnObject(): void
    {
        $response = (new InputRequiredException([
            '0' => ['method' => 'roots/list', 'params' => []],
            '1' => ['method' => 'roots/list', 'params' => []],
        ]))->toJsonRpcResponse(new JsonRpcRequest(
            id: 1,
            method: 'tools/call',
            params: ['name' => 'roots-tool', '_meta' => [MetaKey::PROTOCOL_VERSION->value => ProtocolVersion::LATEST->value, MetaKey::CLIENT_CAPABILITIES->value => ['roots' => []]]],
        ));

        $this->assertStringContainsString('"inputRequests":{"0":', $response->toJson());
    }

    public function testSealsHandlerStateIntoTheRequestState(): void
    {
        $request = new JsonRpcRequest(id: 1, method: 'tools/call', params: ['name' => 'remembering-tool']);

        $decoded = JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'remembering-tool',
                'requestState' => $request->encodeRequestState([], ['order' => 'order-1']),
            ],
        ])->toRequest();

        $this->assertSame(['order' => 'order-1'], $decoded->state());
        $this->assertSame('order-1', $decoded->remember('order', fn (): string => 'never-called'));
    }

    public function testBindsTheRequestStateToTheOriginalArguments(): void
    {
        $issued = (new JsonRpcRequest(id: 1, method: 'tools/call', params: [
            'name' => 'elicitation-tool',
            'arguments' => ['amount' => 1],
        ]))->encodeRequestState([]);

        $replay = fn (array $arguments): Request => JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'elicitation-tool', 'arguments' => $arguments, 'requestState' => $issued],
        ])->toRequest();

        $this->assertSame([], $replay(['amount' => 1])->state());

        $this->expectException(JsonRpcException::class);
        $this->expectExceptionMessage('issued for a different request');

        $replay(['amount' => 1_000_000]);
    }

    public function testBindsRequestStateToStdClassArguments(): void
    {
        $issued = (new JsonRpcRequest(id: 1, method: 'tools/call', params: [
            'name' => 'elicitation-tool',
            'arguments' => (object) ['amount' => 1],
        ]))->encodeRequestState([]);

        $matching = (new JsonRpcRequest(id: 2, method: 'tools/call', params: [
            'name' => 'elicitation-tool',
            'arguments' => (object) ['amount' => 1],
            'requestState' => $issued,
        ]))->toRequest();

        $this->assertSame([], $matching->state());

        $this->expectException(JsonRpcException::class);
        $this->expectExceptionMessage('issued for a different request');

        (new JsonRpcRequest(id: 3, method: 'tools/call', params: [
            'name' => 'elicitation-tool',
            'arguments' => (object) ['amount' => 2],
            'requestState' => $issued,
        ]))->toRequest();
    }

    public function testBindsTheRequestStateToTheServerThatIssuedIt(): void
    {
        $params = ['name' => 'elicitation-tool'];

        $issued = (new JsonRpcRequest(id: 1, method: 'tools/call', params: $params))
            ->forServer(ElicitationServer::class)
            ->encodeRequestState([]);

        $replay = fn (string $server): Request => JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [...$params, 'requestState' => $issued],
        ])->forServer($server)->toRequest();

        $this->assertSame([], $replay(ElicitationServer::class)->state());

        $this->expectException(JsonRpcException::class);
        $this->expectExceptionMessage('issued for a different request');

        $replay(ExampleServer::class);
    }

    public function testIgnoresArgumentKeyOrderWhenBindingTheRequestState(): void
    {
        $issued = (new JsonRpcRequest(id: 1, method: 'tools/call', params: [
            'name' => 'elicitation-tool',
            'arguments' => ['a' => 1, 'b' => 2],
        ]))->encodeRequestState(['first' => ['action' => 'accept']]);

        $request = JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'elicitation-tool', 'arguments' => ['b' => 2, 'a' => 1], 'requestState' => $issued],
        ])->toRequest();

        $this->assertSame(['first' => ['action' => 'accept']], $request->inputResponses());
    }

    public function testRequestsASamplingTurn(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(SamplingTool::class)
            ->assertInputRequired()
            ->respondWith([
                'role' => 'assistant',
                'content' => ['type' => 'text', 'text' => 'Hello.'],
                'model' => 'claude-sonnet-5',
                'stopReason' => 'endTurn',
            ], 'completion')
            ->assertSee('Model said: Hello.');
    }

    public function testRequestsTheClientRoots(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(RootsTool::class)
            ->assertInputRequired()
            ->respondWith(['roots' => [['uri' => 'file:///app', 'name' => 'app']]], 'roots')
            ->assertSee('Roots: file:///app');
    }

    public function testReportsEveryMissingCapabilityInOneProtocolError(): void
    {
        $inputRequiredException = new InputRequiredException([
            'ask' => ['method' => 'elicitation/create', 'params' => ['mode' => 'form', 'message' => 'Who?']],
            'roots' => ['method' => 'roots/list', 'params' => []],
        ]);

        try {
            $inputRequiredException->toJsonRpcResponse(new JsonRpcRequest(
                id: 1,
                method: 'tools/call',
                params: ['name' => 'elicitation-tool', '_meta' => elicitationMeta()],
            ));
        } catch (JsonRpcException $jsonRpcException) {
            $this->assertSame(ErrorCode::MISSING_REQUIRED_CLIENT_CAPABILITY->value, $jsonRpcException->getCode());
            $this->assertSame(
                ['requiredCapabilities' => ['roots' => []]],
                json_decode((string) json_encode($jsonRpcException->data()), true),
            );

            return;
        }

        throw new RuntimeException('The missing capability was not reported.');
    }

    #[DataProvider('disallowedFormProperties')]
    public function testRejectsFormSchemasTheSpecificationDoesNotAllow(array $properties, string $message): void
    {
        $request = new Request(meta: elicitationMeta());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $request->ask('Pick', ['type' => 'object', 'properties' => $properties]);
    }

    /**
     * Supply disallowed form schema properties.
     */
    public static function disallowedFormProperties(): array
    {
        return [
            'nested object' => [['profile' => ['type' => 'object']], 'The [profile] property must be a primitive.'],
            'free array' => [['tags' => ['type' => 'array', 'items' => ['type' => 'string']]], 'The [tags] property must be an enum array.'],
        ];
    }

    public function testAllowsEnumArraysInFormSchemas(): void
    {
        $request = new Request(meta: elicitationMeta());

        $this->expectException(InputRequiredException::class);

        $request->ask('Pick', [
            'type' => 'object',
            'properties' => ['tags' => ['type' => 'array', 'items' => ['enum' => ['a', 'b']]]],
        ]);
    }

    public function testReturnsTheGivenDefaultWhenTheElicitationWasNotAccepted(): void
    {
        $declined = ElicitResponse::from(['action' => 'decline']);

        $this->assertSame('anonymous', $declined->get('name', 'anonymous'));
        $this->assertSame([], $declined->content());

        $this->expectException(LogicException::class);

        $declined->get('name');
    }

    public function testDeclinesAndCancelsThroughTheTestHelpers(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(ElicitationTool::class)->decline()->assertHasErrors(['Declined']);
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(ElicitationTool::class)->cancel()->assertHasErrors(['Cancelled']);
    }

    public function testKeysEachRequestInstanceSeparatelyWithinARound(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(TwoInstanceElicitationTool::class)
            ->assertInputRequired()
            ->respond(['value' => 'first'])
            ->assertInputRequired()
            ->respond(['value' => 'second'])
            ->assertSee('first then second');
    }

    #[DataProvider('invalidSchemaContent')]
    public function testValidatesAcceptedContentAgainstTheRequestedSchema(array $content, string $message): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(ElicitationTool::class)
            ->respond($content)
            ->assertHasErrors([$message]);
    }

    /**
     * Supply invalid accepted form content.
     */
    public static function invalidSchemaContent(): array
    {
        return [
            'missing required' => [[], 'The name field must be present.'],
            'wrong type' => [['name' => ['a' => 1]], 'The name field must be a string.'],
        ];
    }

    public function testRejectsStateThatCannotBeSealedAsJson(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(UnserializableStateTool::class)
            ->assertHasErrors(['The remembered [formatter] value must be JSON serializable.']);
    }

    #[DataProvider('invalidEnumContent')]
    public function testValidatesAcceptedContentAgainstTheAllowedEnumValues(array $content, string $message): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(EnumElicitationTool::class)
            ->respond($content, key: 'colours')
            ->assertHasErrors([$message]);
    }

    /**
     * Supply enum-violating form content.
     */
    public static function invalidEnumContent(): array
    {
        return [
            'outside enum' => [['colour' => 'purple'], 'The selected colour is invalid.'],
            'blank outside enum' => [['colour' => ' '], 'The selected colour is invalid.'],
            'outside one of' => [['colour' => 'red', 'shade' => '#f00'], 'The selected shade is invalid.'],
            'outside item enum' => [['colour' => 'red', 'tags' => ['a', 'z']], 'The selected tags.1 is invalid.'],
            'blank outside item enum' => [['colour' => 'red', 'tags' => [' ']], 'The selected tags.0 is invalid.'],
        ];
    }

    public function testAcceptsContentMatchingTheAllowedEnumValues(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(EnumElicitationTool::class)
            ->respond(['colour' => 'green', 'shade' => '#000', 'tags' => ['a']], key: 'colours')
            ->assertSee('green #000');

        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(EnumElicitationTool::class)
            ->respond(['colour' => 'green', 'shade' => '#000', 'tags' => []], key: 'colours')
            ->assertSee('green #000');
    }

    public function testRefusesToRequestInputOnMethodsTheSpecificationDoesNotAllow(): void
    {
        $inputRequiredException = new InputRequiredException([
            'confirm' => ['method' => 'elicitation/create', 'params' => []],
        ]);

        $this->expectException(JsonRpcException::class);
        $this->expectExceptionMessage('The [completion/complete] method may not request additional input.');

        $inputRequiredException->toJsonRpcResponse(
            new JsonRpcRequest(id: 1, method: 'completion/complete', params: []),
        );
    }

    public function testKeepsASealedAnswerWhenTheRetryTriesToChangeIt(): void
    {
        $issued = (new JsonRpcRequest(id: 1, method: 'tools/call', params: ['name' => 'elicitation-tool']))
            ->encodeRequestState(['first' => ['action' => 'accept', 'content' => ['value' => 'sealed']]], [], ['second' => 'elicitation/create']);

        $request = JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'elicitation-tool',
                'requestState' => $issued,
                'inputResponses' => [
                    'first' => ['action' => 'accept', 'content' => ['value' => 'tampered']],
                    'second' => ['action' => 'accept', 'content' => ['value' => 'answered']],
                ],
            ],
        ])->toRequest();

        $this->assertSame([
            'first' => ['action' => 'accept', 'content' => ['value' => 'sealed']],
            'second' => ['action' => 'accept', 'content' => ['value' => 'answered']],
        ], $request->inputResponses());
    }

    public function testIgnoresAnInputResponseTheServerNeverRequested(): void
    {
        $issued = (new JsonRpcRequest(id: 1, method: 'tools/call', params: ['name' => 'multi-round-elicitation-tool']))
            ->encodeRequestState([], [], ['first' => 'elicitation/create']);

        $request = JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'multi-round-elicitation-tool',
                'requestState' => $issued,
                'inputResponses' => [
                    'first' => ['action' => 'accept', 'content' => ['value' => 'one']],
                    'second' => ['action' => 'accept', 'content' => ['value' => 'unsolicited']],
                ],
            ],
        ])->toRequest();

        $this->assertSame(['first' => ['action' => 'accept', 'content' => ['value' => 'one']]], $request->inputResponses());
    }

    public function testIgnoresInputResponsesSentWithoutTheRequestState(): void
    {
        $request = JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'multi-round-elicitation-tool',
                'inputResponses' => [
                    'first' => ['action' => 'accept', 'content' => ['value' => 'forged']],
                    'second' => ['action' => 'accept', 'content' => ['value' => 'never shown']],
                ],
            ],
        ])->toRequest();

        $this->assertSame([], $request->inputResponses());
    }

    public function testKeepsTheDefaultKeyWhenOnlyTheMessageChangesBetweenRounds(): void
    {
        $keyFor = function (string $message): string {
            try {
                (new Request(meta: elicitationMeta()))->ask($message, ['type' => 'object']);
            } catch (InputRequiredException $inputRequiredException) {
                return (string) array_key_first($inputRequiredException->inputRequests());
            }

            throw new RuntimeException('The request did not require input.');
        };

        $this->assertSame($keyFor('Delete 3 rows?'), $keyFor('Delete 4 rows?'));
    }

    public function testTreatsRequiredAsPresenceAndMinLengthAsNonEmpty(): void
    {
        $rules = ElicitResponse::rulesFor([
            'nickname' => ['type' => 'string'],
            'name' => ['type' => 'string', 'minLength' => 1],
            'code' => ['type' => 'string', 'maxLength' => 2.0],
        ], ['nickname', 'name']);

        $this->assertSame(
            ['nickname' => '', 'name' => 'a'],
            ElicitResponse::from(['action' => 'accept', 'content' => ['nickname' => '', 'name' => 'a']])->validate($rules),
        );
        $this->assertSame(
            ['nickname' => '', 'name' => ' ', 'code' => '  '],
            ElicitResponse::from(['action' => 'accept', 'content' => ['nickname' => '', 'name' => ' ', 'code' => '  ']])->validate($rules),
        );

        foreach ([
            ['nickname' => '', 'name' => ''],
            ['nickname' => '', 'name' => 'a', 'code' => '   '],
        ] as $invalid) {
            try {
                ElicitResponse::from(['action' => 'accept', 'content' => $invalid])->validate($rules);
                $this->fail('Expected string length violation to throw ValidationException.');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[DataProvider('malformedMultiRoundTripParameters')]
    public function testRejectsMalformedMultiRoundTripParameters(array $params, string $message): void
    {
        $this->expectException(JsonRpcException::class);
        $this->expectExceptionMessage($message);

        JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'elicitation-tool', ...$params],
        ])->toRequest();
    }

    /**
     * Supply malformed continuation parameters.
     */
    public static function malformedMultiRoundTripParameters(): array
    {
        return [
            'string input responses' => [['inputResponses' => 'invalid'], 'The [inputResponses] member must be an object.'],
            'listed input responses' => [['inputResponses' => [['action' => 'accept']]], 'The [inputResponses] member must be an object.'],
            'null input responses' => [['inputResponses' => null], 'The [inputResponses] member must be an object.'],
            'numeric request state' => [['requestState' => 123], 'The [requestState] member must be a string.'],
            'null request state' => [['requestState' => null], 'The [requestState] member must be a string.'],
        ];
    }

    #[DataProvider('invalidRestrictedFormSchemas')]
    public function testRejectsFormSchemasOutsideTheRestrictedGrammar(array $schema, string $message): void
    {
        $request = new Request(meta: elicitationMeta());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $request->ask('Pick', $schema);
    }

    /**
     * Supply form schemas violating the restricted grammar.
     */
    public static function invalidRestrictedFormSchemas(): array
    {
        return [
            'non object root' => [['type' => 'string'], 'Form elicitation schemas must declare a root type of [object].'],
            'unknown type' => [
                ['type' => 'object', 'properties' => ['when' => ['type' => 'timestamp']]],
                'The [when] property must declare one of the [string, number, integer, boolean] types.',
            ],
            'missing type' => [
                ['type' => 'object', 'properties' => ['when' => ['description' => 'When?']]],
                'The [when] property must declare one of the [string, number, integer, boolean] types.',
            ],
            'empty enum array' => [
                ['type' => 'object', 'properties' => ['tags' => ['type' => 'array', 'items' => ['enum' => []]]]],
                'The [tags] property must be an enum array.',
            ],
            'anyOf without const' => [
                ['type' => 'object', 'properties' => ['tags' => ['type' => 'array', 'items' => ['anyOf' => [['type' => 'string']]]]]],
                'The [tags] property must be an enum array.',
            ],
            'undeclared required' => [
                ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['nope']],
                'The [required] member may only list declared properties.',
            ],
        ];
    }

    public function testValidatesAcceptedContentAgainstTheSchemaConstraints(): void
    {
        $rules = ElicitResponse::rulesFor([
            'name' => ['type' => 'string', 'minLength' => 3],
            'email' => ['type' => 'string', 'format' => 'email'],
            'age' => ['type' => 'integer', 'minimum' => 18, 'maximum' => 120],
            'tags' => ['type' => 'array', 'maxItems' => 2, 'items' => ['enum' => ['a', 'b', 'c']]],
        ], ['name']);

        try {
            ElicitResponse::from([
                'action' => 'accept',
                'content' => ['name' => 'ab', 'email' => 'nope', 'age' => 7, 'tags' => ['a', 'b', 'c']],
            ])->validate($rules);
            $this->fail('Expected constraint violation to throw ValidationException.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $validated = ElicitResponse::from([
            'action' => 'accept',
            'content' => ['name' => 'octocat', 'email' => 'octocat@example.com', 'age' => 30, 'tags' => ['a']],
        ])->validate($rules);

        $this->assertArrayHasKey('name', $validated);
        $this->assertArrayHasKey('email', $validated);
        $this->assertArrayHasKey('age', $validated);
        $this->assertArrayHasKey('tags', $validated);
    }

    public function testSealsTheRequestStateAsJsonRatherThanPhpSerialization(): void
    {
        $state = (new JsonRpcRequest(id: 1, method: 'tools/call', params: ['name' => 'elicitation-tool']))
            ->encodeRequestState(['confirm' => ['action' => 'accept']], ['order' => 'order-1']);

        $decoded = json_decode(decrypt($state, false), true);

        $this->assertSame(['confirm' => ['action' => 'accept']], $decoded['inputResponses']);
        $this->assertSame(['order' => 'order-1'], $decoded['state']);
    }

    public function testKeepsEarlierAnswersWhenAHandlerThrowsForMoreInputDirectly(): void
    {
        AskThenRootsTool::$rememberCalls = 0;

        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(AskThenRootsTool::class)
            ->respond(['name' => 'octocat'], key: 'name')
            ->assertInputRequired()
            ->respondWith(['roots' => [['uri' => 'file:///app']]], 'roots')
            ->assertSee('octocat (tok-1): file:///app');

        $this->assertSame(1, AskThenRootsTool::$rememberCalls);
    }

    #[DataProvider('unusableElicitationPayloads')]
    public function testRejectsAnUnusableElicitationResponseAsInvalidParams(mixed $action, mixed $content): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(ElicitationTool::class)
            ->respond($content, $action)
            ->assertErrorCode(ErrorCode::INVALID_PARAMS->value);
    }

    /**
     * Supply invalid elicitation response payloads.
     */
    public static function unusableElicitationPayloads(): array
    {
        return [
            'unknown action' => ['maybe', ['name' => 'octocat']],
            'non object content' => ['accept', 'octocat'],
        ];
    }

    public function testRejectsContentThatOnlyLooselyMatchesTheRequestedTypes(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(RememberingTool::class)
            ->respond(['ok' => '1'])
            ->assertHasErrors(['The ok field must be of type boolean.']);

        $rules = ElicitResponse::rulesFor([
            'flag' => ['type' => 'boolean'],
            'count' => ['type' => 'integer'],
            'ratio' => ['type' => 'number'],
            'tags' => ['type' => 'array', 'items' => ['enum' => ['a', 'b']]],
            'id' => ['type' => 'integer', 'enum' => [9007199254740992]],
            'email' => ['type' => 'string', 'format' => 'email'],
            'homepage' => ['type' => 'string', 'format' => 'uri'],
            'when' => ['type' => 'string', 'format' => 'date'],
            'at' => ['type' => 'string', 'format' => 'date-time'],
            'note' => ['type' => 'string'],
        ], ['flag', 'count', 'ratio', 'tags', 'note']);

        $this->assertSame(
            ['flag' => false, 'count' => 1, 'ratio' => 1.5, 'tags' => [], 'note' => ''],
            ElicitResponse::from([
                'action' => 'accept',
                'content' => ['flag' => false, 'count' => 1, 'ratio' => 1.5, 'tags' => [], 'note' => ''],
            ])->validate($rules),
        );

        try {
            ElicitResponse::from([
                'action' => 'accept',
                'content' => [
                    'flag' => ' ',
                    'count' => ' ',
                    'ratio' => '',
                    'tags' => ' ',
                    'id' => 9007199254740993,
                    'email' => ' ',
                    'homepage' => '',
                    'when' => ' ',
                    'at' => ' ',
                    'note' => '',
                ],
            ])->validate($rules);
            $this->fail('Expected blank values and out-of-set integers to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertSame([
                'flag' => ['The flag field must be of type boolean.'],
                'count' => ['The count field must be of type integer.'],
                'ratio' => ['The ratio field must be of type number.'],
                'tags' => ['The tags field must be of type array.'],
                'id' => ['The selected id is invalid.'],
                'email' => ['The email field is required.'],
                'homepage' => ['The homepage field is required.'],
                'when' => ['The when field is required.'],
                'at' => ['The at field is required.'],
            ], $exception->errors());
        }
    }

    public function testDropsContentTheRequestedSchemaDoesNotDeclare(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(ContentElicitationTool::class)
            ->respond(['name' => 'octocat', 'admin' => true])
            ->assertSee('{"name":"octocat"}');
    }

    public function testValidatesTheDateFormatAsAFullDate(): void
    {
        $rules = ElicitResponse::rulesFor(['when' => ['type' => 'string', 'format' => 'date']], ['when']);

        $this->assertSame(
            ['when' => '2026-09-30'],
            ElicitResponse::from(['action' => 'accept', 'content' => ['when' => '2026-09-30']])->validate($rules),
        );

        $this->expectException(ValidationException::class);

        ElicitResponse::from(['action' => 'accept', 'content' => ['when' => '09/30/2026']])->validate($rules);
    }

    public function testBindsTheRequestStateToTheOAuthClient(): void
    {
        $userWithClient = fn (string $clientId): GenericUser => new class(['id' => 1, 'client' => $clientId]) extends GenericUser {
            /**
             * Return the OAuth token carrying the client identifier.
             */
            public function token(): stdClass
            {
                return (object) ['client_id' => $this->client];
            }
        };

        $params = ['name' => 'elicitation-tool'];

        $this->actingAs($userWithClient('client-a'));
        $issued = (new JsonRpcRequest(id: 1, method: 'tools/call', params: $params))->encodeRequestState([]);

        $replay = fn (): Request => JsonRpcRequest::from([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [...$params, 'requestState' => $issued],
        ])->toRequest();

        $this->assertSame([], $replay()->state());

        $this->actingAs($userWithClient('client-b'));

        $this->expectException(JsonRpcException::class);
        $this->expectExceptionMessage('issued for a different request');

        $replay();
    }

    public function testValidatesSpecialPropertyKeysFormatsAndWholeFloatIntegers(): void
    {
        $rules = ElicitResponse::rulesFor([
            '0' => ['type' => 'string', 'minLength' => 1],
            'contact.email' => ['type' => 'string', 'format' => 'email'],
            'a*b' => ['type' => 'string'],
            'uri' => ['type' => 'string', 'format' => 'uri'],
            'timestamp' => ['type' => 'string', 'format' => 'date-time'],
            'count' => ['type' => 'integer', 'minimum' => 1],
            'user.tags' => ['type' => 'array', 'items' => ['enum' => ['alpha', 'beta']]],
        ], ['0', 'contact.email', 'a*b', 'uri', 'timestamp', 'count', 'user.tags']);

        $valid = [
            '0' => 'zero',
            'contact.email' => 'dev@example.com',
            'a*b' => 'literal',
            'uri' => 'mailto:dev@example.com',
            'timestamp' => '2026-09-30T12:30:45Z',
            'count' => 1.0,
            'user.tags' => ['alpha'],
        ];

        $this->assertSame($valid, ElicitResponse::from(['action' => 'accept', 'content' => $valid])->validate($rules));

        $alternateValid = [
            ...$valid,
            'uri' => 'urn:isbn:0451450523',
            'timestamp' => '2026-09-30t12:30:45.5+02:00',
            'count' => 1e18,
        ];
        $this->assertSame($alternateValid, ElicitResponse::from(['action' => 'accept', 'content' => $alternateValid])->validate($rules));

        foreach ([
            ['user.tags' => ['gamma']],
            ['uri' => '/relative/path'],
            ['timestamp' => '2026-09-30'],
            ['timestamp' => 'tomorrow'],
            ['timestamp' => '2026-09-30T12:30:45'],
            ['timestamp' => '2026-09-30T24:00:00Z'],
            ['timestamp' => '2026-02-30T12:30:45Z'],
            ['timestamp' => "2026-09-30T12:30:45Z\n"],
            ['count' => 1.5],
            ['count' => '1'],
        ] as $override) {
            try {
                ElicitResponse::from(['action' => 'accept', 'content' => [...$valid, ...$override]])->validate($rules);
                $this->fail('Expected validation failure for ' . json_encode($override));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testBindsRequestStateToWireObjectAndListArgumentShapes(): void
    {
        $fromWire = static function (string $argumentsJson, ?string $requestState = null): JsonRpcRequest {
            $statePart = $requestState !== null ? ',"requestState":' . json_encode($requestState, JSON_THROW_ON_ERROR) : '';
            $raw = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"elicitation-tool","arguments":' . $argumentsJson . $statePart . '}}';
            $request = JsonRpcRequest::from(json_decode($raw, true, flags: JSON_THROW_ON_ERROR));
            $request->source = $raw;

            return $request;
        };

        $state = $fromWire('{"payload":{},"b":1,"a":2}')->encodeRequestState([]);

        $this->assertSame([], $fromWire('{"a":2,"b":1,"payload":{}}', $state)->toRequest()->state());

        try {
            $fromWire('{"a":2,"b":1,"payload":[]}', $state)->toRequest();
            $this->fail('Expected empty object vs empty list arguments to fail requestState scope verification.');
        } catch (JsonRpcException $exception) {
            $this->assertStringContainsString('issued for a different request', $exception->getMessage());
        }

        $numericState = $fromWire('{"items":{"0":"child"}}')->encodeRequestState([]);

        $this->expectException(JsonRpcException::class);
        $this->expectExceptionMessage('issued for a different request');

        $fromWire('{"items":["child"]}', $numericState)->toRequest();
    }

    public function testConvertsInputRequiredFromCustomStreamingMethodAndPropagatesCancellation(): void
    {
        $transport = new ArrayTransport;
        $server = new class($transport) extends Server {
            protected function boot(): void
            {
                $this->addMethod('tools/call', LazyInputCallToolMethod::class);
            }
        };
        $server->start();

        $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'lazy',
                '_meta' => elicitationMeta(),
            ],
        ], JSON_THROW_ON_ERROR));

        $this->assertCount(2, $transport->sent);
        $this->assertSame('stream/step', json_decode($transport->sent[0], true, flags: JSON_THROW_ON_ERROR)['method']);

        $firstResult = json_decode($transport->sent[1], true, flags: JSON_THROW_ON_ERROR)['result'];
        $this->assertSame('input_required', $firstResult['resultType']);

        $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'lazy',
                '_meta' => elicitationMeta(),
                'requestState' => $firstResult['requestState'],
                'inputResponses' => [
                    'confirm' => ['action' => 'accept', 'content' => ['ok' => true]],
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $finalResult = json_decode($transport->sent[3], true, flags: JSON_THROW_ON_ERROR)['result'];
        $this->assertSame('1:yes', $finalResult['content'][0]['text']);

        $chained = null;

        try {
            try {
                throw new CanceledException('cancelled');
            } finally {
                throw new InputRequiredException([
                    'confirm' => ['method' => 'elicitation/create', 'params' => ['mode' => 'form', 'message' => 'Confirm']],
                ]);
            }
        } catch (InputRequiredException $exception) {
            $chained = $exception;
        }

        $this->expectExceptionObject($chained);

        $chained->toJsonRpcResponse(
            new JsonRpcRequest(id: 3, method: 'tools/call', params: ['name' => 'lazy', '_meta' => elicitationMeta()]),
        );
    }

    public function testRefusesInputRequestsTheSpecificationDoesNotDefine(): void
    {
        $inputRequiredException = new InputRequiredException([
            'custom' => ['method' => 'custom/ask', 'params' => []],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The [custom/ask] input request is not supported.');

        $inputRequiredException->toJsonRpcResponse(
            new JsonRpcRequest(id: 1, method: 'tools/call', params: ['name' => 'elicitation-tool', '_meta' => elicitationMeta()]),
        );
    }

    public function testPreservesNumericInputResponseKeysOverTheWireAndInTestHelper(): void
    {
        ElicitationServer::withClientCapabilities(inputCapabilities())->tool(NumericKeyInputsTool::class)
            ->assertInputRequired()
            ->respond(['value' => 'first'], key: '0')
            ->assertInputRequired()
            ->respond(['value' => 'second'], key: '9')
            ->assertSee('first and second');

        $transport = new ArrayTransport;
        $server = new ElicitationServer($transport);
        $server->start();

        $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'numeric-key-inputs-tool',
                '_meta' => elicitationMeta(),
            ],
        ], JSON_THROW_ON_ERROR));

        $first = json_decode($transport->sent[0], true, flags: JSON_THROW_ON_ERROR)['result'];
        $state = $first['requestState'];

        $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'numeric-key-inputs-tool',
                '_meta' => elicitationMeta(),
                'requestState' => $state,
                'inputResponses' => (object) ['0' => ['action' => 'accept', 'content' => ['value' => 'zero']]],
            ],
        ], JSON_THROW_ON_ERROR));

        $second = json_decode($transport->sent[1], true, flags: JSON_THROW_ON_ERROR)['result'];
        $this->assertSame('input_required', $second['resultType']);

        $server->handle(json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'numeric-key-inputs-tool',
                '_meta' => elicitationMeta(),
                'requestState' => $second['requestState'],
                'inputResponses' => (object) ['9' => ['action' => 'accept', 'content' => ['value' => 'nine']]],
            ],
        ], JSON_THROW_ON_ERROR));

        $final = json_decode($transport->sent[2], true, flags: JSON_THROW_ON_ERROR)['result'];
        $this->assertSame('zero and nine', $final['content'][0]['text']);

        $server->handle('{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"numeric-key-inputs-tool","_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{"elicitation":{}}},"inputResponses":[]}}');

        $rejected = json_decode($transport->sent[3], true, flags: JSON_THROW_ON_ERROR)['error'];
        $this->assertSame(ErrorCode::INVALID_PARAMS->value, $rejected['code']);
        $this->assertStringContainsString('The [inputResponses] member must be an object.', $rejected['message']);
    }

    public function testIsolatesRememberedStateAndInputResponsesAcrossConcurrentCoroutines(): void
    {
        parallel([
            static function (): void {
                ElicitationServer::withClientCapabilities(inputCapabilities())
                    ->tool(ConcurrentRememberingTool::class, ['label' => 'alpha'])
                    ->assertInputRequired()
                    ->respond(['ok' => true])
                    ->assertOk()
                    ->assertSee('alpha:yes');
            },
            static function (): void {
                ElicitationServer::withClientCapabilities(inputCapabilities())
                    ->tool(ConcurrentRememberingTool::class, ['label' => 'beta'])
                    ->assertInputRequired()
                    ->respond(['ok' => false])
                    ->assertOk()
                    ->assertSee('beta:no');
            },
        ]);
    }
}
