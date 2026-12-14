<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\Anthropic;

use Closure;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Ai\Ai;
use Hypervel\Ai\Attributes\MaxSteps;
use Hypervel\Ai\Events\StepFailed;
use Hypervel\Ai\Exceptions\StreamErrorException;
use Hypervel\Ai\Gateway\StepContext;
use Hypervel\Ai\Gateway\StepResult;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\PendingStep;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Streaming\Events\Citation as CitationEvent;
use Hypervel\Ai\Streaming\Events\Error;
use Hypervel\Ai\Streaming\Events\ProviderToolEvent;
use Hypervel\Ai\Streaming\Events\ReasoningDelta;
use Hypervel\Ai\Streaming\Events\ReasoningEnd;
use Hypervel\Ai\Streaming\Events\ReasoningStart;
use Hypervel\Ai\Streaming\Events\StreamEnd;
use Hypervel\Ai\Streaming\Events\StreamStart;
use Hypervel\Ai\Streaming\Events\TextDelta;
use Hypervel\Ai\Streaming\Events\TextEnd;
use Hypervel\Ai\Streaming\Events\TextStart;
use Hypervel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Hypervel\Ai\Streaming\Events\ToolResult as ToolResultEvent;
use Hypervel\JsonSchema\JsonSchema;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\Fixtures\Agents\ProviderOptionsWithToolsAgent;
use Hypervel\Tests\Ai\Fixtures\AnthropicHelpers;
use Hypervel\Tests\Ai\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_search;
use function array_values;
use function end;
use function Hypervel\Tests\Ai\Fixtures\toolInputEvents;
use function implode;
use function iterator_to_array;
use function json_decode;

require_once __DIR__ . '/../../../Fixtures/helpers.php';

class StreamingTest extends TestCase
{
    use AnthropicHelpers;

    public function testStreamingEmitsTextEvents(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Hello']),
                    $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => ' world']),
                    $this->contentBlockStop(0),
                    $this->messageDelta('end_turn', 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $this->assertInstanceOf(StreamStart::class, $events[0]);
        $this->assertInstanceOf(TextStart::class, $events[1]);
        $this->assertInstanceOf(TextDelta::class, $events[2]);
        $this->assertSame('Hello', $events[2]->delta);
        $this->assertInstanceOf(TextDelta::class, $events[3]);
        $this->assertSame(' world', $events[3]->delta);
        $this->assertInstanceOf(TextEnd::class, $events[4]);
        $this->assertInstanceOf(StreamEnd::class, $events[5]);
    }

    public function testStreamingReportsTheTextBlocksOfOneStepAsASingleMessage(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'First']),
                    $this->contentBlockStop(0),
                    $this->contentBlockStart(1, ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search']),
                    $this->contentBlockStop(1),
                    $this->contentBlockStart(2, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(2, ['type' => 'text_delta', 'text' => 'Second']),
                    $this->contentBlockStop(2),
                    $this->messageDelta('end_turn', 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $textStarts = array_values(array_filter($events, fn ($e): bool => $e instanceof TextStart));
        $textEnds = array_values(array_filter($events, fn ($e): bool => $e instanceof TextEnd));
        $textDeltas = array_values(array_filter($events, fn ($e): bool => $e instanceof TextDelta));

        // A web search closes the text block and reopens it mid-answer. Reporting each block as
        // its own message made an AG-UI client draw one answer as several, so the step opens and
        // closes exactly one message, and closes it only once the last block has been sent...
        $this->assertCount(1, $textStarts);
        $this->assertCount(1, $textEnds);
        $this->assertCount(2, $textDeltas);
        $this->assertSame($textStarts[0]->messageId, $textEnds[0]->messageId);
        $this->assertSame($textStarts[0]->messageId, $textDeltas[0]->messageId);
        $this->assertSame($textStarts[0]->messageId, $textDeltas[1]->messageId);
        $this->assertSame('First', $textDeltas[0]->delta);
        $this->assertSame("\n\nSecond", $textDeltas[1]->delta);
        $this->assertGreaterThan(array_search($textDeltas[1], $events, true), array_search($textEnds[0], $events, true));
    }

    public function testStreamingKeepsAThinkingBlockOutOfTheMessageTheStepsTextBelongsTo(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'First']),
                    $this->contentBlockStop(0),
                    $this->contentBlockStart(1, ['type' => 'thinking', 'thinking' => '']),
                    $this->contentBlockDelta(1, ['type' => 'thinking_delta', 'thinking' => 'Pondering']),
                    $this->contentBlockStop(1),
                    $this->contentBlockStart(2, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(2, ['type' => 'text_delta', 'text' => 'Second']),
                    $this->contentBlockStop(2),
                    $this->messageDelta('end_turn', 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $textStarts = array_values(array_filter($events, fn ($e): bool => $e instanceof TextStart));
        $textEnds = array_values(array_filter($events, fn ($e): bool => $e instanceof TextEnd));
        $textDeltas = array_values(array_filter($events, fn ($e): bool => $e instanceof TextDelta));
        $reasoningStarts = array_values(array_filter($events, fn ($e): bool => $e instanceof ReasoningStart));
        $reasoningEnds = array_values(array_filter($events, fn ($e): bool => $e instanceof ReasoningEnd));
        $reasoningDeltas = array_values(array_filter($events, fn ($e): bool => $e instanceof ReasoningDelta));

        // Text spans that a thinking block interrupts still belong to one message, and the
        // thinking carries its own ID so the two never merge into each other...
        $this->assertCount(1, $textStarts);
        $this->assertCount(1, $textEnds);
        $this->assertCount(1, $reasoningStarts);
        $this->assertCount(1, $reasoningEnds);
        $this->assertSame($textStarts[0]->messageId, $textDeltas[0]->messageId);
        $this->assertSame($textStarts[0]->messageId, $textDeltas[1]->messageId);
        $this->assertNotSame($textStarts[0]->messageId, $reasoningDeltas[0]->reasoningId);
        $this->assertSame('FirstSecond', TextDelta::combine($events));
        $this->assertSame('Pondering', $reasoningDeltas[0]->delta);
    }

    public function testStreamingHandlesToolCalls(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'FixedNumberGenerator', 'input' => '']),
                        $this->contentBlockDelta(0, ['type' => 'input_json_delta', 'partial_json' => '{}']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('tool_use', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'The number is 72019']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 10),
                    ]),
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents(agent: new ProviderOptionsWithToolsAgent);

        $toolCallEvents = array_values(array_filter($events, fn ($e): bool => $e instanceof ToolCallEvent));

        $this->assertNotEmpty($toolCallEvents);
        $this->assertSame('FixedNumberGenerator', $toolCallEvents[0]->toolCall->name);
        $this->assertSame('toolu_1', $toolCallEvents[0]->toolCall->id);
        $this->assertSame('The number is 72019', TextDelta::combine($events));
    }

    public function testStreamingEmitsTheToolInputAsItArrivesBeforeTheToolCall(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'FixedNumberGenerator', 'input' => '']),
                        // Anthropic opens a tool input with an empty fragment, which carries no delta...
                        $this->contentBlockDelta(0, ['type' => 'input_json_delta', 'partial_json' => '']),
                        $this->contentBlockDelta(0, ['type' => 'input_json_delta', 'partial_json' => '{"sta']),
                        $this->contentBlockDelta(0, ['type' => 'input_json_delta', 'partial_json' => 'rt":1}']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('tool_use', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'The number is 72019']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 10),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents(agent: new ProviderOptionsWithToolsAgent);

        $this->assertSame([
            ['start', 'toolu_1', 'FixedNumberGenerator'],
            ['delta', 'toolu_1', '{"sta'],
            ['delta', 'toolu_1', 'rt":1}'],
            ['call', 'toolu_1', ['start' => 1]],
        ], toolInputEvents($events));
    }

    public function testStreamingFailsAToolCallTheLengthLimitCutOffInsteadOfCallingIt(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'thinking', 'thinking' => '']),
                    $this->contentBlockDelta(0, ['type' => 'thinking_delta', 'thinking' => 'Let me check']),
                    $this->contentBlockDelta(0, ['type' => 'signature_delta', 'signature' => 'sig_1']),
                    $this->contentBlockStop(0),
                    $this->contentBlockStart(1, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'FixedNumberGenerator', 'input' => '']),
                    $this->contentBlockDelta(1, ['type' => 'input_json_delta', 'partial_json' => '{"sta']),
                    $this->contentBlockStop(1),
                    $this->messageDelta('max_tokens', 5),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents(agent: new ProviderOptionsWithToolsAgent);

        $this->assertSame([
            ['start', 'toolu_1', 'FixedNumberGenerator'],
            ['delta', 'toolu_1', '{"sta'],
            ['error', 'toolu_1', '{"sta'],
        ], toolInputEvents($events));

        $streamEnd = collect($events)->last();

        $this->assertInstanceOf(StreamEnd::class, $streamEnd);
        $this->assertSame([], $streamEnd->steps[0]->toolCalls);
        $this->assertSame([], $streamEnd->steps[0]->replayBlocks);
    }

    public function testStreamingFailsMalformedToolInputOnToolUseStopAndPreservesThinkingForValidCalls(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'thinking', 'thinking' => '']),
                        $this->contentBlockDelta(0, ['type' => 'thinking_delta', 'thinking' => 'Planning']),
                        $this->contentBlockDelta(0, ['type' => 'signature_delta', 'signature' => 'sig_valid']),
                        $this->contentBlockStop(0),
                        $this->contentBlockStart(1, ['type' => 'tool_use', 'id' => 'toolu_valid', 'name' => 'FixedNumberGenerator', 'input' => '']),
                        $this->contentBlockDelta(1, ['type' => 'input_json_delta', 'partial_json' => '{}']),
                        $this->contentBlockStop(1),
                        $this->contentBlockStart(2, ['type' => 'tool_use', 'id' => 'toolu_invalid', 'name' => 'FixedNumberGenerator', 'input' => '']),
                        $this->contentBlockDelta(2, ['type' => 'input_json_delta', 'partial_json' => '{"start":']),
                        $this->contentBlockStop(2),
                        $this->messageDelta('tool_use', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Done']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents(agent: new ProviderOptionsWithToolsAgent);

        $this->assertSame([
            ['start', 'toolu_valid', 'FixedNumberGenerator'],
            ['delta', 'toolu_valid', '{}'],
            ['call', 'toolu_valid', []],
            ['start', 'toolu_invalid', 'FixedNumberGenerator'],
            ['delta', 'toolu_invalid', '{"start":'],
            ['error', 'toolu_invalid', '{"start":'],
        ], toolInputEvents($events));

        $toolResultIds = array_values(array_map(
            fn (ToolResultEvent $event): string => $event->toolResult->id,
            array_filter($events, fn ($event): bool => $event instanceof ToolResultEvent),
        ));

        $this->assertSame(['toolu_valid'], $toolResultIds);

        $followUpAssistant = json_decode(Http::recorded()[1][0]->body(), true)['messages'][1]['content'];

        $this->assertSame([
            ['type' => 'thinking', 'thinking' => 'Planning', 'signature' => 'sig_valid'],
            ['type' => 'tool_use', 'id' => 'toolu_valid', 'name' => 'FixedNumberGenerator', 'input' => []],
        ], $followUpAssistant);
    }

    public function testStreamingKeepsSyntheticStructuredOutputToolInternal(): void
    {
        config(['ai.providers.anthropic' => [
            ...config('ai.providers.anthropic'),
            'use_native_structured_output' => false,
        ]]);

        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'tool_use', 'id' => 'toolu_structured', 'name' => 'output_structured_data', 'input' => '']),
                    $this->contentBlockDelta(0, ['type' => 'input_json_delta', 'partial_json' => '{"answer":42}']),
                    $this->contentBlockStop(0),
                    $this->messageDelta('tool_use', 5),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $provider = Ai::textProvider('anthropic');
        $stream = $provider->textGateway()->generateStreamStep(
            'inv-1',
            $provider,
            $provider->defaultTextModel(),
            null,
            [new UserMessage('Answer')],
            [],
            ['answer' => JsonSchema::integer()],
            null,
            null,
            new StepContext,
        );

        $events = iterator_to_array($stream, false);
        $step = $stream->getReturn();

        Http::assertSent(fn ($request): bool => $request->data()['tools'][0]['name'] === 'output_structured_data'
            && ! array_key_exists('eager_input_streaming', $request->data()['tools'][0]));

        $this->assertSame([], toolInputEvents($events));
        $this->assertSame(['answer' => 42], $step->structured);
        $this->assertSame([], $step->toolCalls);
        $this->assertSame([], $step->replayBlocks);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testStreamingReusesTheCodeExecutionContainerOnTheFollowUpRequest(bool $editedFirstStep): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'FixedNumberGenerator', 'input' => '']),
                        $this->contentBlockDelta(0, ['type' => 'input_json_delta', 'partial_json' => '{}']),
                        $this->contentBlockStop(0),
                        [
                            'type' => 'message_delta',
                            'delta' => ['stop_reason' => 'tool_use', 'container' => ['id' => 'container_123', 'expires_at' => '2026-11-08T11:00:00Z']],
                            'usage' => ['output_tokens' => 5],
                        ],
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'The number is 72019']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 10),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $this->collectStreamEvents(agent: (new ProviderOptionsWithToolsAgent)->withMiddleware([
            fn (PendingStep $step, Closure $next): StepResult => $next($editedFirstStep && $step->isFirstStep() ? $step->withMessages([new UserMessage('Summarized')]) : $step),
        ]));

        $recorded = Http::recorded();

        $this->assertCount(2, $recorded);
        $this->assertArrayNotHasKey('container', $recorded[0][0]->data());
        $this->assertSame('container_123', $recorded[1][0]->data()['container']);
    }

    #[TestWith([null])]
    #[TestWith(['container_override'])]
    public function testStreamingCarriesOverTheContainerAStepRanInWhenItsResponseOmitsIt(?string $override): void
    {
        $toolCallResponse = fn (string $id, array $delta): array => [
            'body' => $this->ssePayload([
                $this->messageStart(),
                $this->contentBlockStart(0, ['type' => 'tool_use', 'id' => $id, 'name' => 'FixedNumberGenerator', 'input' => '']),
                $this->contentBlockDelta(0, ['type' => 'input_json_delta', 'partial_json' => '{}']),
                $this->contentBlockStop(0),
                ['type' => 'message_delta', 'delta' => $delta, 'usage' => ['output_tokens' => 5]],
            ]),
            'status' => 200,
            'headers' => ['Content-Type' => 'text/event-stream'],
        ];

        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(...$toolCallResponse('toolu_1', ['stop_reason' => 'tool_use', 'container' => ['id' => 'container_123', 'expires_at' => '2026-11-08T11:00:00Z']])),
                Http::response(...$toolCallResponse('toolu_2', ['stop_reason' => 'tool_use'])),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'The numbers are 72019']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 10),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $steps = 0;

        $this->collectStreamEvents(agent: (new #[MaxSteps(3)] class extends ProviderOptionsWithToolsAgent {})->withMiddleware([
            function (PendingStep $step, Closure $next) use (&$steps, $override): StepResult {
                return $next(++$steps === 2 && $override !== null ? $step->withProviderOptions(['container' => $override]) : $step);
            },
        ]));

        $recorded = Http::recorded();

        $this->assertCount(3, $recorded);
        $this->assertSame($override ?? 'container_123', $recorded[1][0]->data()['container']);
        $this->assertSame($override ?? 'container_123', $recorded[2][0]->data()['container']);
    }

    public function testStreamingRunsToolCallsWhenTheMessageEndsWithEndTurn(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Let me generate two numbers.']),
                        $this->contentBlockStop(0),
                        $this->contentBlockStart(1, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'FixedNumberGenerator', 'input' => '']),
                        $this->contentBlockDelta(1, ['type' => 'input_json_delta', 'partial_json' => '{}']),
                        $this->contentBlockStop(1),
                        $this->contentBlockStart(2, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(2, ['type' => 'text_delta', 'text' => 'And another one.']),
                        $this->contentBlockStop(2),
                        $this->contentBlockStart(3, ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'FixedNumberGenerator', 'input' => '']),
                        $this->contentBlockDelta(3, ['type' => 'input_json_delta', 'partial_json' => '{}']),
                        $this->contentBlockStop(3),
                        $this->messageDelta('end_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Both numbers are 72019']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 10),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents(agent: new ProviderOptionsWithToolsAgent);

        $toolResultEvents = array_values(array_filter($events, fn ($e): bool => $e instanceof ToolResultEvent));

        $this->assertCount(2, Http::recorded());
        $this->assertCount(2, $toolResultEvents);
        $this->assertSame('toolu_1', $toolResultEvents[0]->toolResult->id);
        $this->assertSame('toolu_2', $toolResultEvents[1]->toolResult->id);
        $this->assertStringEndsWith('Both numbers are 72019', TextDelta::combine($events));
    }

    public function testStreamingHandlesThinkingBlocks(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'thinking', 'thinking' => '']),
                    $this->contentBlockDelta(0, ['type' => 'thinking_delta', 'thinking' => 'Let me think...']),
                    $this->contentBlockStop(0),
                    $this->contentBlockStart(1, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(1, ['type' => 'text_delta', 'text' => 'Answer']),
                    $this->contentBlockStop(1),
                    $this->messageDelta('end_turn', 15),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $eventTypes = array_map(fn (object $event): string => $event::class, $events);
        $this->assertContains(ReasoningStart::class, $eventTypes);
        $this->assertContains(ReasoningDelta::class, $eventTypes);
        $this->assertContains(ReasoningEnd::class, $eventTypes);

        $reasoningDelta = array_values(array_filter($events, fn ($e): bool => $e instanceof ReasoningDelta))[0];
        $this->assertSame('Let me think...', $reasoningDelta->delta);
    }

    public function testStreamingHandlesServerToolUse(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search']),
                    $this->contentBlockStop(0),
                    $this->contentBlockStart(1, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(1, ['type' => 'text_delta', 'text' => 'Result']),
                    $this->contentBlockStop(1),
                    $this->messageDelta('end_turn', 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $providerEvents = array_values(array_filter($events, fn ($e): bool => $e instanceof ProviderToolEvent));

        $this->assertCount(2, $providerEvents);
        $this->assertSame('started', $providerEvents[0]->status);
        $this->assertSame('srvtoolu_1', $providerEvents[0]->itemId);
        $this->assertSame('anthropic', $providerEvents[0]->provider);
        $this->assertSame('completed', $providerEvents[1]->status);
    }

    public function testStreamingHandlesProviderToolResults(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]),
                    $this->contentBlockStop(0),
                    $this->contentBlockStart(1, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(1, ['type' => 'text_delta', 'text' => 'Found it']),
                    $this->contentBlockStop(1),
                    $this->messageDelta('end_turn', 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $providerEvents = array_values(array_filter($events, fn ($e): bool => $e instanceof ProviderToolEvent));

        $this->assertNotEmpty($providerEvents);
        $this->assertSame('result_received', $providerEvents[0]->status);
        $this->assertSame('web_search_tool_result', $providerEvents[0]->type);
    }

    public function testStreamingPauseTurnTriggersFollowUpStreamWithAssistantReplayed(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'server_tool_use', 'id' => 'srvtoolu_pause', 'name' => 'web_search']),
                        $this->contentBlockDelta(0, ['type' => 'input_json_delta', 'partial_json' => '{"query":"hypervel ai"}']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('pause_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Resumed']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents();

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        $followUpBody = $recorded[1][0]->data();
        $lastMessage = end($followUpBody['messages']);

        $this->assertSame('assistant', $lastMessage['role']);
        $this->assertSame('server_tool_use', $lastMessage['content'][0]['type']);
        $this->assertInstanceOf(stdClass::class, $lastMessage['content'][0]['input']);
        $this->assertSame('hypervel ai', $lastMessage['content'][0]['input']->query);

        $textDeltas = array_values(array_filter($events, fn ($e): bool => $e instanceof TextDelta));
        $this->assertNotEmpty($textDeltas);
        $this->assertSame('Resumed', $textDeltas[0]->delta);
    }

    public function testStreamingReplaysTextBlocksAroundAServerToolWithoutTheSeparator(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'First']),
                        $this->contentBlockStop(0),
                        $this->contentBlockStart(1, ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search']),
                        $this->contentBlockStop(1),
                        $this->contentBlockStart(2, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(2, ['type' => 'text_delta', 'text' => 'Second']),
                        $this->contentBlockStop(2),
                        $this->messageDelta('pause_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->messageDelta('end_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents();

        $followUpBody = Http::recorded()[1][0]->data();
        $replayed = end($followUpBody['messages'])['content'];

        $this->assertSame(['First', 'Second'], [$replayed[0]['text'], $replayed[2]['text']]);
        $this->assertSame("First\n\nSecond", TextDelta::combine($events));
    }

    public function testStreamingDoesNotSeparateTextAfterAServerToolWhenTheModelAlreadyEndedTheLine(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => "First\n"]),
                    $this->contentBlockStop(0),
                    $this->contentBlockStart(1, ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search']),
                    $this->contentBlockStop(1),
                    $this->contentBlockStart(2, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(2, ['type' => 'text_delta', 'text' => 'Second']),
                    $this->contentBlockStop(2),
                    $this->messageDelta('end_turn', 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $textDeltas = array_values(array_filter($this->collectStreamEvents(), fn ($e): bool => $e instanceof TextDelta));

        $this->assertSame(["First\n", 'Second'], array_map(fn (TextDelta $e): string => $e->delta, $textDeltas));
    }

    public function testStreamingContinuesAPausedStepThatRanNoToolsWithoutASeparator(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'The latest figures show that']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('pause_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => ' revenue grew.']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents();

        $textDeltas = array_values(array_filter($events, fn ($e): bool => $e instanceof TextDelta));

        $this->assertSame('The latest figures show that revenue grew.', implode('', array_map(fn (TextDelta $e): string => $e->delta, $textDeltas)));
        $this->assertSame('The latest figures show that revenue grew.', TextDelta::combine($events));
    }

    public function testStreamingSeparatesTextResumedAfterAPausedServerTool(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Let me check.']),
                        $this->contentBlockStop(0),
                        $this->contentBlockStart(1, ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search']),
                        $this->contentBlockStop(1),
                        $this->messageDelta('pause_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Revenue grew.']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents();

        $textDeltas = array_values(array_filter($events, fn ($e): bool => $e instanceof TextDelta));

        $this->assertSame("Let me check.\n\nRevenue grew.", implode('', array_map(fn (TextDelta $e): string => $e->delta, $textDeltas)));
        $this->assertSame("Let me check.\n\nRevenue grew.", TextDelta::combine($events));
    }

    public function testStreamingSeparatesTextResumedAfterATurnPausedTwice(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Let me check.']),
                        $this->contentBlockStop(0),
                        $this->contentBlockStart(1, ['type' => 'server_tool_use', 'id' => 'srvtoolu_1', 'name' => 'web_search']),
                        $this->contentBlockStop(1),
                        $this->messageDelta('pause_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_1', 'content' => []]),
                        $this->contentBlockStop(0),
                        $this->contentBlockStart(1, ['type' => 'server_tool_use', 'id' => 'srvtoolu_2', 'name' => 'web_search']),
                        $this->contentBlockStop(1),
                        $this->messageDelta('pause_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        $this->messageStart(),
                        $this->contentBlockStart(0, ['type' => 'web_search_tool_result', 'tool_use_id' => 'srvtoolu_2', 'content' => []]),
                        $this->contentBlockStop(0),
                        $this->contentBlockStart(1, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(1, ['type' => 'text_delta', 'text' => 'Revenue grew.']),
                        $this->contentBlockStop(1),
                        $this->messageDelta('end_turn', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents();

        $textDeltas = array_values(array_filter($events, fn ($e): bool => $e instanceof TextDelta));

        $this->assertSame("Let me check.\n\nRevenue grew.", implode('', array_map(fn (TextDelta $e): string => $e->delta, $textDeltas)));
        $this->assertSame("Let me check.\n\nRevenue grew.", TextDelta::combine($events));
    }

    public function testStreamingErrorEventStopsStream(): void
    {
        $error = $this->overloadedErrorAfter([]);

        $this->assertSame('overloaded_error', $error->type);
        $this->assertSame('Server overloaded', $error->message);
    }

    public function testStreamingErrorKeepsTheUsageReportedBeforeIt(): void
    {
        Event::fake([StepFailed::class]);

        $error = $this->overloadedErrorAfter([
            $this->messageStart(),
            $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
            $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Partial']),
        ]);

        $this->assertEquals(new TextUsage(10, 0), $error->usage);
        $this->assertSame([
            'input_tokens' => 10,
            'output_tokens' => 0,
            'cache_read_input_tokens' => null,
            'cache_write_input_tokens' => null,
            'reasoning_tokens' => null,
        ], $error->toArray()['usage']);
        Event::assertDispatched(StepFailed::class, fn (StepFailed $event): bool => $event->usage === $error->usage);
    }

    public function testStreamingErrorAfterAMessageDeltaKeepsItsCumulativeUsage(): void
    {
        $delta = $this->messageDelta('end_turn', 12);
        $delta['usage']['input_tokens'] = null;

        $error = $this->overloadedErrorAfter([
            $this->messageStart(),
            $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
            $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Partial']),
            $delta,
        ]);

        $this->assertEquals(new TextUsage(10, 12), $error->usage);
    }

    public function testReadFailureKeepsTheReportedUsageAndOriginalException(): void
    {
        Event::fake([StepFailed::class]);
        $source = Utils::streamFor($this->ssePayload([$this->messageStart()]));
        $timeout = new RuntimeException('Read timed out');
        $body = FnStream::decorate($source, [
            'eof' => static fn (): bool => false,
            'read' => static fn (int $length): string => $source->eof() ? throw $timeout : $source->read($length),
        ]);
        Http::fake(['api.anthropic.com/*' => Http::response($body, headers: ['Content-Type' => 'text/event-stream'])]);

        $caught = null;
        try {
            $this->collectStreamEvents();
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertSame($timeout, $caught);
        Event::assertDispatched(StepFailed::class, fn (StepFailed $event): bool => $event->exception === $timeout && $event->usage == new TextUsage(10, 0));
    }

    public function testStreamingErrorBeforeAnyUsageReportsNone(): void
    {
        Event::fake([StepFailed::class]);

        $this->assertNull($this->overloadedErrorAfter([])->usage);
        Event::assertDispatched(StepFailed::class, fn (StepFailed $event): bool => $event->usage === null);
    }

    /**
     * Return the provider error that terminates the supplied stream.
     */
    private function overloadedErrorAfter(array $chunks): Error
    {
        $chunks[] = ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Server overloaded']];
        Http::fake(['api.anthropic.com/*' => Http::response(
            body: $this->ssePayload($chunks),
            headers: ['Content-Type' => 'text/event-stream'],
        )]);

        try {
            $this->collectStreamEvents();
            $this->fail('Expected the stream to fail.');
        } catch (StreamErrorException $exception) {
            $this->assertInstanceOf(Error::class, $exception->error);

            return $exception->error;
        }
    }

    public function testStreamEndingBeforeTheCompletionEventThrows(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(
            body: $this->ssePayload([
                $this->messageStart(),
                $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Partial answer']),
            ]),
            headers: ['Content-Type' => 'text/event-stream'],
        )]);

        try {
            $this->collectStreamEvents();
            $this->fail('Expected an incomplete stream.');
        } catch (StreamErrorException $exception) {
            $this->assertSame('The provider stream ended before the response was complete.', $exception->getMessage());
            $this->assertEquals(new TextUsage(10, 0), $exception->error?->usage);
        }
    }

    public function testALaterMessageDeltaWithoutAStopReasonKeepsTheStopReason(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(
            body: $this->ssePayload([
                $this->messageStart(),
                $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Hello']),
                $this->contentBlockStop(0),
                $this->messageDelta('end_turn', 5),
                ['type' => 'message_delta', 'delta' => [], 'usage' => ['output_tokens' => 7]],
            ]),
            headers: ['Content-Type' => 'text/event-stream'],
        )]);

        $events = $this->collectStreamEvents();

        $this->assertInstanceOf(StreamEnd::class, end($events));
        $this->assertSame(FinishReason::Stop->value, end($events)->reason);
    }

    public function testStreamingCapturesInputTokensFromMessageStart(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    [
                        'type' => 'message_start',
                        'message' => [
                            'id' => 'msg_1',
                            'model' => 'claude-sonnet-4-6',
                            'role' => 'assistant',
                            'content' => [],
                            'usage' => [
                                'input_tokens' => 42,
                                'output_tokens' => 0,
                                'cache_creation_input_tokens' => 100,
                                'cache_read_input_tokens' => 50,
                            ],
                        ],
                    ],
                    $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Hello']),
                    $this->contentBlockStop(0),
                    $this->messageDelta('end_turn', 10, thinkingTokens: 6),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $streamEnd = array_values(array_filter($events, fn ($e): bool => $e instanceof StreamEnd))[0];

        $this->assertSame(192, $streamEnd->usage->inputTokens);
        $this->assertSame(10, $streamEnd->usage->outputTokens);
        $this->assertSame(100, $streamEnd->usage->cacheWriteInputTokens);
        $this->assertSame(50, $streamEnd->usage->cacheReadInputTokens);
        $this->assertSame(6, $streamEnd->usage->reasoningTokens);
    }

    public function testStreamingPrefersTheCumulativeUsageReportedOnMessageDelta(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    [
                        'type' => 'message_start',
                        'message' => [
                            'id' => 'msg_1',
                            'model' => 'claude-sonnet-4-6',
                            'role' => 'assistant',
                            'content' => [],
                            'usage' => [
                                'input_tokens' => 2679,
                                'output_tokens' => 3,
                                'cache_creation_input_tokens' => 0,
                                'cache_read_input_tokens' => 0,
                            ],
                        ],
                    ],
                    $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Hello']),
                    $this->contentBlockStop(0),
                    [
                        'type' => 'message_delta',
                        'delta' => ['stop_reason' => 'end_turn'],
                        'usage' => [
                            'input_tokens' => 10682,
                            'output_tokens' => 510,
                            'cache_creation_input_tokens' => 25,
                            'cache_read_input_tokens' => 75,
                        ],
                    ],
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $streamEnd = array_values(array_filter($events, fn ($e): bool => $e instanceof StreamEnd))[0];

        $this->assertSame(10782, $streamEnd->usage->inputTokens);
        $this->assertSame(510, $streamEnd->usage->outputTokens);
        $this->assertSame(25, $streamEnd->usage->cacheWriteInputTokens);
        $this->assertSame(75, $streamEnd->usage->cacheReadInputTokens);
    }

    public function testStreamingToolLoopEmitsASingleStreamEndWithAccumulatedUsage(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::sequence([
                Http::response(
                    body: $this->ssePayload([
                        [
                            'type' => 'message_start',
                            'message' => [
                                'id' => 'msg_1',
                                'model' => 'claude-sonnet-4-6',
                                'role' => 'assistant',
                                'content' => [],
                                'usage' => [
                                    'input_tokens' => 10,
                                    'output_tokens' => 0,
                                    'cache_creation_input_tokens' => 3,
                                    'cache_read_input_tokens' => 2,
                                ],
                            ],
                        ],
                        $this->contentBlockStart(0, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'FixedNumberGenerator', 'input' => '']),
                        $this->contentBlockDelta(0, ['type' => 'input_json_delta', 'partial_json' => '{}']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('tool_use', 5),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
                Http::response(
                    body: $this->ssePayload([
                        [
                            'type' => 'message_start',
                            'message' => [
                                'id' => 'msg_2',
                                'model' => 'claude-sonnet-4-6',
                                'role' => 'assistant',
                                'content' => [],
                                'usage' => [
                                    'input_tokens' => 20,
                                    'output_tokens' => 0,
                                    'cache_creation_input_tokens' => 7,
                                    'cache_read_input_tokens' => 8,
                                ],
                            ],
                        ],
                        $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                        $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'The number is 72019']),
                        $this->contentBlockStop(0),
                        $this->messageDelta('end_turn', 10),
                    ]),
                    status: 200,
                    headers: ['Content-Type' => 'text/event-stream'],
                ),
            ]),
        ]);

        $events = $this->collectStreamEvents(agent: new ProviderOptionsWithToolsAgent);

        $streamEnds = array_values(array_filter($events, fn ($e): bool => $e instanceof StreamEnd));

        $this->assertCount(1, $streamEnds);
        $this->assertSame(FinishReason::Stop->value, $streamEnds[0]->reason);
        $this->assertSame(50, $streamEnds[0]->usage->inputTokens);
        $this->assertSame(15, $streamEnds[0]->usage->outputTokens);
        $this->assertSame(10, $streamEnds[0]->usage->cacheWriteInputTokens);
        $this->assertSame(10, $streamEnds[0]->usage->cacheReadInputTokens);
    }

    #[DataProvider('finishReasons')]
    public function testStreamingFinishReasonMapsCorrectly(string $apiReason, FinishReason $expected): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(0, ['type' => 'text_delta', 'text' => 'Hello']),
                    $this->contentBlockStop(0),
                    $this->messageDelta($apiReason, 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $streamEnd = array_values(array_filter($events, fn ($e): bool => $e instanceof StreamEnd))[0];

        $this->assertSame($expected->value, $streamEnd->reason);
    }

    /**
     * Provide the provider's finish reasons and their normalized values.
     */
    public static function finishReasons(): array
    {
        return [
            'end_turn maps to Stop' => ['end_turn', FinishReason::Stop],
            'stop_sequence maps to Stop' => ['stop_sequence', FinishReason::Stop],
            'max_tokens maps to Length' => ['max_tokens', FinishReason::Length],
            'model_context_window_exceeded maps to Length' => ['model_context_window_exceeded', FinishReason::Length],
            'refusal maps to ContentFilter' => ['refusal', FinishReason::ContentFilter],
            'tool_use without tool blocks normalizes to Stop (StreamEnd still emitted)' => ['tool_use', FinishReason::Stop],
        ];
    }

    public function testStreamingEmitsACitationForAFetchedUrl(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, [
                        'type' => 'web_fetch_tool_result',
                        'tool_use_id' => 'srvtoolu_1',
                        'content' => [
                            'type' => 'web_fetch_result',
                            'url' => 'https://example.com/article',
                            'content' => ['type' => 'document', 'title' => 'Article Title'],
                        ],
                    ]),
                    $this->contentBlockStop(0),
                    $this->contentBlockStart(1, ['type' => 'text', 'text' => '']),
                    $this->contentBlockDelta(1, ['type' => 'text_delta', 'text' => 'The article argues X.']),
                    $this->contentBlockStop(1),
                    $this->messageDelta('end_turn', 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $citations = array_values(array_filter($events, fn ($e): bool => $e instanceof CitationEvent));

        $this->assertCount(1, $citations);
        $this->assertSame('https://example.com/article', $citations[0]->citation->url);
        $this->assertSame('Article Title', $citations[0]->citation->title);
    }

    public function testStreamingSkipsCitationsForAFailedFetch(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, [
                        'type' => 'web_fetch_tool_result',
                        'tool_use_id' => 'srvtoolu_1',
                        'content' => ['type' => 'web_fetch_tool_result_error', 'error_code' => 'url_not_accessible'],
                    ]),
                    $this->contentBlockStop(0),
                    $this->messageDelta('end_turn', 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $citations = array_filter($this->collectStreamEvents(), fn ($e): bool => $e instanceof CitationEvent);

        $this->assertEmpty($citations);
    }

    public function testStreamingEmitsOneCitationPerCitedWebSearchSource(): void
    {
        $citation = ['type' => 'citations_delta', 'citation' => ['type' => 'web_search_result_location', 'url' => 'https://laravel-news.com/laravel-13', 'title' => 'Laravel 13', 'cited_text' => 'Laravel 13', 'encrypted_index' => 'xyz']];

        Http::fake([
            'api.anthropic.com/*' => Http::response(
                body: $this->ssePayload([
                    $this->messageStart(),
                    $this->contentBlockStart(0, [
                        'type' => 'web_search_tool_result',
                        'tool_use_id' => 'srvtoolu_1',
                        'content' => [
                            ['type' => 'web_search_result', 'url' => 'https://laravel.com/docs/releases', 'title' => 'Release Notes', 'encrypted_content' => 'abc', 'page_age' => null],
                            ['type' => 'web_search_result', 'url' => 'https://laravel-news.com/laravel-13', 'title' => 'Laravel 13', 'encrypted_content' => 'def', 'page_age' => null],
                        ],
                    ]),
                    $this->contentBlockStop(0),
                    $this->contentBlockStart(1, ['type' => 'text', 'text' => '', 'citations' => []]),
                    $this->contentBlockDelta(1, $citation),
                    $this->contentBlockDelta(1, ['type' => 'text_delta', 'text' => 'The latest version is Laravel 13.']),
                    $this->contentBlockStop(1),
                    $this->contentBlockStart(2, ['type' => 'text', 'text' => '', 'citations' => []]),
                    $this->contentBlockDelta(2, $citation),
                    $this->contentBlockDelta(2, ['type' => 'text_delta', 'text' => ' It ships with PHP 8.3 support.']),
                    $this->contentBlockStop(2),
                    $this->messageDelta('end_turn', 10),
                ]),
                status: 200,
                headers: ['Content-Type' => 'text/event-stream'],
            ),
        ]);

        $events = $this->collectStreamEvents();

        $citations = array_map(
            fn (CitationEvent $e): array => [$e->citation->url, $e->citation->title],
            array_values(array_filter($events, fn ($e): bool => $e instanceof CitationEvent)),
        );

        $this->assertSame([['https://laravel-news.com/laravel-13', 'Laravel 13']], $citations);

        $step = collect($events)->first(fn ($e): bool => $e instanceof StreamEnd)->steps->sole();

        $this->assertSame(['https://laravel-news.com/laravel-13'], $step->meta->citations->pluck('url')->all());
        $this->assertSame([$citation['citation']], $step->replayBlocks[1]['citations']);
        $this->assertSame([$citation['citation']], $step->replayBlocks[2]['citations']);
    }
}
