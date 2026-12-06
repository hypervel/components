<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\OpenAiCompatible;

use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\HasProviderOptions;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Events\StepFailed;
use Hypervel\Ai\Exceptions\StreamErrorException;
use Hypervel\Ai\Promptable;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Streaming\Events\Error;
use Hypervel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Hypervel\Ai\Streaming\Events\ToolInputError;
use Hypervel\Ai\Streaming\Events\ToolResult as ToolResultEvent;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Client\Request;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\Fixtures\Agents\AttributeAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\AttributeToolChoiceAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\MultiStepToolAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\NestedStructuredAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\StructuredAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\ToolChoiceAgent;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function array_column;
use function array_key_exists;
use function array_map;
use function Hypervel\Ai\agent;
use function Hypervel\Tests\Ai\Fixtures\toolInputEvents;
use function implode;
use function json_decode;
use function json_encode;

require_once __DIR__ . '/../../../Fixtures/helpers.php';

class OpenAiCompatibleTest extends TestCase
{
    /**
     * Configure the OpenAI-compatible provider.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('ai.providers.openai-compatible', [
            'driver' => 'openai-compatible',
            'url' => 'http://localhost:1234/v1',
            'key' => 'test-key',
            'models' => ['text' => ['default' => 'local-model']],
        ]);
    }

    public function testThrowsWhenNoUrlIsConfigured(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("requires a 'url'");
        config(['ai.providers.openai-compatible' => [
            'driver' => 'openai-compatible',
            'key' => 'test-key',
            'models' => ['text' => ['default' => 'local-model']],
        ]]);

        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('Hello')]);

        agent()->prompt('Hello', provider: 'openai-compatible');
    }

    public function testThrowsWhenNoDefaultModelIsConfiguredAndNoneIsPassed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a default text model');
        config(['ai.providers.openai-compatible' => [
            'driver' => 'openai-compatible',
            'url' => 'http://localhost:1234/v1',
            'key' => 'test-key',
        ]]);

        agent()->prompt('Hello', provider: 'openai-compatible');
    }

    public function testTextRequestsUseTheConfiguredBaseUrlAndPath(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('Hello from local model')]);

        $response = agent()->prompt('Hello', provider: 'openai-compatible');

        $this->assertSame('Hello from local model', $response->text);
        $this->assertSame('openai-compatible', $response->meta->provider);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://localhost:1234/v1/chat/completions');
    }

    public function testRequestSendsBearerTokenAuthorization(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('Hello')]);

        agent()->prompt('Hello', provider: 'openai-compatible');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function testRequestOmitsAuthorizationHeaderWhenNoKeyIsConfigured(): void
    {
        config(['ai.providers.openai-compatible' => [
            ...config('ai.providers.openai-compatible'),
            'key' => null,
        ]]);

        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('Hello')]);

        agent()->prompt('Hello', provider: 'openai-compatible');

        Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization'));
    }

    public function testRequestWorksWhenTheKeyIsAbsentFromTheConfigEntirely(): void
    {
        config(['ai.providers.openai-compatible' => [
            'driver' => 'openai-compatible',
            'url' => 'http://localhost:1234/v1',
            'models' => ['text' => ['default' => 'local-model']],
        ]]);

        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('Hello')]);

        agent()->prompt('Hello', provider: 'openai-compatible');

        Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization'));
    }

    public function testStructuredOutputDefaultsToJsonSchemaResponseFormat(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('{"symbol": "Au"}')]);

        (new StructuredAgent)->prompt('What is the symbol for Gold?', provider: 'openai-compatible');

        Http::assertSent(function (Request $request): bool {
            $format = data_get(json_decode($request->body(), true), 'response_format');

            return $format['type'] === 'json_schema'
                && $format['json_schema']['strict'] === true;
        });
    }

    public function testStructuredOutputWithoutStrictAttributeSendsStrictFalseInResponseFormat(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('{"elements": []}')]);

        (new NestedStructuredAgent)->prompt('List elements.', provider: 'openai-compatible');

        Http::assertSent(function (Request $request): bool {
            $format = data_get(json_decode($request->body(), true), 'response_format');

            return $format['type'] === 'json_schema'
                && $format['json_schema']['strict'] === false;
        });
    }

    public function testStructuredResponseIsCorrectlyParsed(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('{"symbol": "Au"}')]);

        $response = (new StructuredAgent)->prompt('What is the symbol for Gold?', provider: 'openai-compatible');

        $this->assertSame('Au', $response->structured['symbol']);
    }

    public function testStructuredResponseToleratesAMarkdownCodeFence(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse("```json\n" . '{"symbol": "Au"}' . "\n```")]);

        $response = (new StructuredAgent)->prompt('What is the symbol for Gold?', provider: 'openai-compatible');

        $this->assertSame('Au', $response->structured['symbol']);
    }

    public function testRequiredToolChoiceForcesTheModelToCallATool(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('42')]);

        (new ToolChoiceAgent('required'))->prompt('Give me a number', provider: 'openai-compatible');

        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['tool_choice'] === 'required');
    }

    public function testRequiredToolChoiceCanBeSetViaAttribute(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('42')]);

        (new AttributeToolChoiceAgent)->prompt('Give me a number', provider: 'openai-compatible');

        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['tool_choice'] === 'required');
    }

    #[DataProvider('toolCallResponses')]
    public function testNamedToolChoiceForcesASpecificFunction(bool $streamed, string $finishReason): void
    {
        $message = ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
            'index' => 0,
            'id' => 'call_1',
            'type' => 'function',
            'function' => ['name' => 'custom_named_tool', 'arguments' => '{}'],
        ]]];
        $data = [
            'model' => 'local-model',
            'choices' => [['index' => 0, $streamed ? 'delta' : 'message' => $message, 'finish_reason' => $finishReason]],
        ];

        Http::fake(['*' => Http::sequence([
            Http::response($streamed ? 'data: ' . json_encode($data) . "\n\ndata: [DONE]\n\n" : $data),
            $streamed ? $this->fakeOpenAiCompatibleStream() : $this->fakeOpenAiCompatibleResponse('Hello'),
        ])]);

        $agent = new ToolChoiceAgent(['tool' => 'custom_named_tool']);
        $response = $streamed
            ? $agent->stream('Give me a number', provider: 'openai-compatible')->each(fn (): true => true)
            : $agent->prompt('Give me a number', provider: 'openai-compatible');

        $this->assertSame('Hello', $response->text);
        Http::assertSentCount(2);

        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['tool_choice'] === [
            'type' => 'function',
            'function' => ['name' => 'custom_named_tool'],
        ]);

        $body = json_decode(Http::recorded()[1][0]->body(), true);
        $toolResult = collect($body['messages'])->firstWhere('role', 'tool');
        $this->assertSame('call_1', $toolResult['tool_call_id']);
        $this->assertSame('ok', $toolResult['content']);
    }

    /**
     * Provide buffered and streamed tool-call finish reasons.
     */
    public static function toolCallResponses(): array
    {
        return [
            [false, 'stop'],
            [false, 'tool_calls'],
            [true, 'stop'],
            [true, 'tool_calls'],
        ];
    }

    public function testNoneToolChoicePreventsToolCalls(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('Sure')]);

        (new ToolChoiceAgent('none'))->prompt('Just talk', provider: 'openai-compatible');

        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['tool_choice'] === 'none');
    }

    public function testMaxTokensUsesTheMaxTokensFieldByDefault(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('Hello')]);

        (new AttributeAgent)->prompt('Hello', provider: 'openai-compatible');

        Http::assertSent(function (Request $request): bool {
            $body = json_decode($request->body(), true);

            return data_get($body, 'max_tokens') === 4096
                && ! array_key_exists('max_completion_tokens', $body);
        });
    }

    public function testResponseUsageIsParsedUsingTheOpenaiStandardShape(): void
    {
        Http::fake(['*' => Http::response([
            'id' => 'chatcmpl-1',
            'object' => 'chat.completion',
            'model' => 'local-model',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => 'Hello'],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => 100,
                'completion_tokens' => 50,
                'prompt_tokens_details' => ['cached_tokens' => 40],
                'completion_tokens_details' => ['reasoning_tokens' => 10],
            ],
        ])]);

        $response = agent()->prompt('Hello', provider: 'openai-compatible');

        $this->assertSame(100, $response->usage->inputTokens);
        $this->assertSame(50, $response->usage->outputTokens);
        $this->assertSame(40, $response->usage->cacheReadInputTokens);
        $this->assertSame(10, $response->usage->reasoningTokens);
    }

    public function testReadFailurePreservesContinuousUsageAndTheTransportException(): void
    {
        Event::fake([StepFailed::class]);
        $source = Utils::streamFor('data: ' . json_encode([
            'choices' => [['index' => 0, 'delta' => ['content' => 'Partial']]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2],
        ]) . "\n\n");
        $timeout = new RuntimeException('Read timed out');
        $body = FnStream::decorate($source, [
            'eof' => static fn (): bool => false,
            'read' => static fn (int $length): string => $source->eof() ? throw $timeout : $source->read($length),
        ]);
        Http::fake(['*' => Http::response($body)]);

        $caught = null;
        try {
            agent()->stream('Hello', provider: 'openai-compatible')->each(fn (): true => true);
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($timeout, $caught);
        Event::assertDispatched(StepFailed::class, fn (StepFailed $event): bool => $event->exception === $timeout && $event->usage == new TextUsage(10, 2));
    }

    #[DataProvider('failedStreams')]
    public function testStreamingFailureKeepsReportedUsage(?array $errorFrame, string $type, string $message): void
    {
        $stream = 'data: ' . json_encode([
            'choices' => [['index' => 0, 'delta' => ['content' => 'Partial'], 'finish_reason' => null]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2],
        ]) . "\n\n";
        if ($errorFrame !== null) {
            $stream .= 'data: ' . json_encode($errorFrame) . "\n\n";
        }
        Http::fake(['*' => Http::response($stream)]);

        $error = null;

        try {
            agent()->stream('Hello', provider: 'openai-compatible')->each(fn (): true => true);
        } catch (StreamErrorException $exception) {
            $error = $exception->error;
        }

        $this->assertInstanceOf(Error::class, $error);
        $this->assertSame($type, $error->type);
        $this->assertSame($message, $error->message);
        $this->assertEquals(new TextUsage(10, 2), $error->usage);
    }

    /**
     * Provide error and premature EOF endings for a partially consumed response.
     */
    public static function failedStreams(): array
    {
        return [
            'premature EOF' => [null, 'incomplete_stream', 'The provider stream ended before the response was complete.'],
            'numeric error code' => [['error' => ['code' => 500, 'message' => 'Generation failed']], '500', 'Generation failed'],
        ];
    }

    public function testStreamingOmitsStreamOptionsByDefault(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleStream()]);

        foreach (agent()->stream('Hello', provider: 'openai-compatible') as $event) {
            // drain the stream
        }

        Http::assertSent(function (Request $request): bool {
            $body = json_decode($request->body(), true);

            return $body['stream'] === true
                && ! array_key_exists('stream_options', $body);
        });
    }

    public function testStreamingSendsStreamOptionsWhenConfiguredOnTheInstance(): void
    {
        config(['ai.providers.openai-compatible' => [
            ...config('ai.providers.openai-compatible'),
            'stream_options' => ['include_usage' => true],
        ]]);

        Http::fake(['*' => $this->fakeOpenAiCompatibleStream()]);

        foreach (agent()->stream('Hello', provider: 'openai-compatible') as $event) {
            // drain the stream
        }

        Http::assertSent(fn (Request $request): bool => data_get(json_decode($request->body(), true), 'stream_options.include_usage') === true);
    }

    public function testStreamingSendsStreamOptionsSuppliedViaProviderOptions(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleStream()]);

        $agent = new class implements Agent, HasProviderOptions {
            use Promptable;

            /**
             * Get the agent instructions.
             */
            public function instructions(): string
            {
                return 'You are a helpful assistant.';
            }

            /**
             * Get the provider options.
             */
            public function providerOptions(Lab|string $provider): array
            {
                return ['stream_options' => ['include_usage' => true]];
            }
        };

        foreach ($agent->stream('Hello', provider: 'openai-compatible') as $event) {
            // drain the stream
        }

        Http::assertSent(fn (Request $request): bool => data_get(json_decode($request->body(), true), 'stream_options.include_usage') === true);
    }

    public function testCustomNamedInstancesUseTheirOwnConfiguredBaseUrlAndModel(): void
    {
        config(['ai.providers.lm-studio' => [
            'driver' => 'openai-compatible',
            'url' => 'http://localhost:4321/v1',
            'key' => 'lm-studio-key',
            'models' => ['text' => ['default' => 'lm-studio-model']],
        ]]);

        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('Hello from LM Studio')]);

        $response = agent()->prompt('Hello', provider: 'lm-studio');

        $this->assertSame('Hello from LM Studio', $response->text);
        $this->assertSame('lm-studio', $response->meta->provider);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://localhost:4321/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer lm-studio-key')
            && data_get(json_decode($request->body(), true), 'model') === 'lm-studio-model');
    }

    public function testNamedInstancesResolveProviderOptionsByTheirInstanceName(): void
    {
        config(['ai.providers.lm-studio' => [
            'driver' => 'openai-compatible',
            'url' => 'http://localhost:4321/v1',
            'key' => 'lm-studio-key',
            'models' => ['text' => ['default' => 'lm-studio-model']],
        ]]);

        config(['ai.providers.vllm' => [
            'driver' => 'openai-compatible',
            'url' => 'http://localhost:8000/v1',
            'key' => 'vllm-key',
            'models' => ['text' => ['default' => 'vllm-model']],
        ]]);

        Http::fake(['*' => $this->fakeOpenAiCompatibleResponse('Hello')]);

        $agent = new class implements Agent, HasProviderOptions {
            use Promptable;

            /**
             * Get the agent instructions.
             */
            public function instructions(): string
            {
                return 'You are a helpful assistant.';
            }

            /**
             * Get the provider options.
             */
            public function providerOptions(Lab|string $provider): array
            {
                return match ($provider) {
                    'lm-studio' => ['top_k' => 40],
                    'vllm' => ['top_k' => 10],
                    default => [],
                };
            }
        };

        $agent->prompt('Hello', provider: 'lm-studio');
        $agent->prompt('Hello', provider: 'vllm');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://localhost:4321/v1/chat/completions'
            && data_get(json_decode($request->body(), true), 'top_k') === 40);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://localhost:8000/v1/chat/completions'
            && data_get(json_decode($request->body(), true), 'top_k') === 10);
    }

    public function testPromptingRunsAToolCallThatFinishesWithStop(): void
    {
        Http::fakeSequence()
            ->push([
                'id' => 'chatcmpl-123',
                'object' => 'chat.completion',
                'model' => 'local-model',
                'choices' => [[
                    'index' => 0,
                    'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [$this->fakeOpenAiCompatibleToolCall('call_123', '{}')]],
                    'finish_reason' => 'stop',
                ]],
            ])
            ->pushResponse($this->fakeOpenAiCompatibleResponse('Done'));

        $response = (new MultiStepToolAgent)->prompt('Generate', provider: 'openai-compatible');

        $this->assertCount(1, $response->toolResults);
        $this->assertSame('Done', $response->text);
    }

    public function testStreamingRunsAToolCallThatArrivesWithoutAnIndex(): void
    {
        Http::fakeSequence()
            ->pushResponse($this->fakeOpenAiCompatibleToolCallStream([
                [$this->fakeOpenAiCompatibleToolCall('call_123', '')],
                [['function' => ['arguments' => '{}']]],
            ], 'tool_calls'))
            ->pushResponse($this->fakeOpenAiCompatibleStream());

        $events = collect((new MultiStepToolAgent)->stream('Generate', provider: 'openai-compatible'));

        $this->assertCount(1, $events->filter(fn ($event): bool => $event instanceof ToolCallEvent));
        $this->assertCount(1, $events->filter(fn ($event): bool => $event instanceof ToolResultEvent));
    }

    public function testStreamingRunsAToolCallThatFinishesWithStop(): void
    {
        Http::fakeSequence()
            ->pushResponse($this->fakeOpenAiCompatibleToolCallStream([
                [['index' => 0] + $this->fakeOpenAiCompatibleToolCall('call_123', '{}')],
            ], 'stop'))
            ->pushResponse($this->fakeOpenAiCompatibleStream());

        $events = collect((new MultiStepToolAgent)->stream('Generate', provider: 'openai-compatible'));

        $this->assertCount(1, $events->filter(fn ($event): bool => $event instanceof ToolCallEvent));
        $this->assertCount(1, $events->filter(fn ($event): bool => $event instanceof ToolResultEvent));
    }

    public function testStreamingRunsTwoWholeToolCallsThatArriveWithoutAnIndex(): void
    {
        Http::fakeSequence()
            ->pushResponse($this->fakeOpenAiCompatibleToolCallStream([
                [$this->fakeOpenAiCompatibleToolCall('call_1', '{}')],
                [$this->fakeOpenAiCompatibleToolCall('call_2', '{}')],
            ], 'tool_calls'))
            ->pushResponse($this->fakeOpenAiCompatibleStream());

        $events = collect((new MultiStepToolAgent)->stream('Generate', provider: 'openai-compatible'));

        $this->assertCount(2, $events->filter(fn ($event): bool => $event instanceof ToolCallEvent));
        $this->assertCount(2, $events->filter(fn ($event): bool => $event instanceof ToolResultEvent));
    }

    public function testStreamingRoutesAnIdentifiedFragmentWithoutAnIndexToItsOwnCall(): void
    {
        Http::fakeSequence()
            ->pushResponse($this->fakeOpenAiCompatibleToolCallStream([
                [$this->fakeOpenAiCompatibleToolCall('call_1', '{"min":')],
                [$this->fakeOpenAiCompatibleToolCall('call_2', '{}')],
                [['id' => 'call_1', 'function' => ['arguments' => '1}']]],
            ], 'tool_calls'))
            ->pushResponse($this->fakeOpenAiCompatibleStream());

        $events = collect((new MultiStepToolAgent)->stream('Generate', provider: 'openai-compatible'));

        $toolCalls = $events->filter(fn ($event): bool => $event instanceof ToolCallEvent)
            ->map(fn (ToolCallEvent $event): array => [$event->toolCall->id, $event->toolCall->arguments])
            ->values()
            ->all();

        $this->assertSame([['call_1', ['min' => 1]], ['call_2', []]], $toolCalls);
    }

    public function testStreamingEmitsTheToolInputAsItArrivesBeforeTheToolCall(): void
    {
        Http::fakeSequence()
            ->pushResponse($this->fakeOpenAiCompatibleToolCallStream([
                [$this->fakeOpenAiCompatibleToolCall('call_123', '')],
                [['function' => ['arguments' => '{"sta']]],
                [['function' => ['arguments' => 'rt":1}']]],
            ], 'tool_calls'))
            ->pushResponse($this->fakeOpenAiCompatibleStream());

        $events = (new MultiStepToolAgent)->stream('Generate', provider: 'openai-compatible');

        $this->assertSame([
            ['start', 'call_123', 'FixedNumberGenerator'],
            ['delta', 'call_123', '{"sta'],
            ['delta', 'call_123', 'rt":1}'],
            ['call', 'call_123', ['start' => 1]],
        ], toolInputEvents($events));
    }

    public function testStreamingEmitsNoToolInputForACallWhoseIdArrivesAfterItStarts(): void
    {
        Http::fakeSequence()
            ->pushResponse($this->fakeOpenAiCompatibleToolCallStream([
                [['index' => 0, 'function' => ['name' => 'FixedNumberGenerator', 'arguments' => '{"sta']]],
                [['index' => 0, 'id' => 'call_123', 'function' => ['arguments' => 'rt":1}']]],
            ], 'tool_calls'))
            ->pushResponse($this->fakeOpenAiCompatibleStream());

        $events = toolInputEvents((new MultiStepToolAgent)->stream('Generate', provider: 'openai-compatible'));

        $this->assertSame(['call'], array_column($events, 0));
        $this->assertSame(['start' => 1], $events[0][2]);
    }

    public function testStreamingFailsToolCallsCutOffByTheLengthLimitInsteadOfRunningThem(): void
    {
        Http::fake(['*' => $this->fakeOpenAiCompatibleToolCallStream([
            [['index' => 0] + $this->fakeOpenAiCompatibleToolCall('call_123', '{"min":')],
        ], 'length')]);

        $events = collect((new MultiStepToolAgent)->stream('Generate', provider: 'openai-compatible'));
        $errors = $events->whereInstanceOf(ToolInputError::class)->values();

        $this->assertEmpty($events->filter(fn ($event): bool => $event instanceof ToolCallEvent));
        $this->assertEmpty($events->filter(fn ($event): bool => $event instanceof ToolResultEvent));
        $this->assertCount(1, $errors);
        $this->assertSame('call_123', $errors[0]->toolId);
        $this->assertSame('{"min":', $errors[0]->input);
    }

    /**
     * Create a chat completion response.
     */
    protected function fakeOpenAiCompatibleResponse(string $content): PromiseInterface
    {
        return Http::response([
            'id' => 'chatcmpl-123',
            'object' => 'chat.completion',
            'model' => 'local-model',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => $content],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]);
    }

    /**
     * Create a tool call for the fixed number generator.
     */
    protected function fakeOpenAiCompatibleToolCall(string $id, string $arguments): array
    {
        return [
            'id' => $id,
            'type' => 'function',
            'function' => ['name' => 'FixedNumberGenerator', 'arguments' => $arguments],
        ];
    }

    /**
     * Create a chat stream of tool call deltas.
     *
     * @param array<int, array<int, array>> $toolCallDeltas
     */
    protected function fakeOpenAiCompatibleToolCallStream(array $toolCallDeltas, string $finish): PromiseInterface
    {
        $chunk = fn (array $delta, ?string $finish = null): string => 'data: ' . json_encode([
            'id' => 'chatcmpl-123',
            'object' => 'chat.completion.chunk',
            'model' => 'local-model',
            'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]],
        ]);

        $body = implode("\n\n", [
            ...array_map(fn (array $toolCalls): string => $chunk(['tool_calls' => $toolCalls]), $toolCallDeltas),
            $chunk([], $finish),
            'data: [DONE]',
        ]) . "\n\n";

        return Http::response($body, 200, ['Content-Type' => 'text/event-stream']);
    }

    /**
     * Create a completed chat stream.
     */
    protected function fakeOpenAiCompatibleStream(): PromiseInterface
    {
        $chunk = fn (array $delta, ?string $finish = null): string => 'data: ' . json_encode([
            'id' => 'chatcmpl-123',
            'object' => 'chat.completion.chunk',
            'model' => 'local-model',
            'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finish]],
        ]);

        $body = implode("\n\n", [
            $chunk(['role' => 'assistant', 'content' => 'Hello']),
            $chunk([], 'stop'),
            'data: [DONE]',
        ]) . "\n\n";

        return Http::response($body, 200, ['Content-Type' => 'text/event-stream']);
    }
}
