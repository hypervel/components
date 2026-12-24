<?php

declare(strict_types=1);

namespace Hypervel\Ai\Streaming\Protocols;

use Generator;
use Hypervel\Ai\AgentUserInteraction\AgentUserInteraction;
use Hypervel\Ai\Approvals\PendingApproval;
use Hypervel\Ai\Exceptions\ApprovalMismatchException;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\Data\ToolCall as ToolCallData;
use Hypervel\Ai\Responses\Data\UrlCitation;
use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Ai\Streaming\Events\Citation;
use Hypervel\Ai\Streaming\Events\Error;
use Hypervel\Ai\Streaming\Events\ProviderToolEvent;
use Hypervel\Ai\Streaming\Events\ReasoningDelta;
use Hypervel\Ai\Streaming\Events\ReasoningEnd;
use Hypervel\Ai\Streaming\Events\ReasoningStart;
use Hypervel\Ai\Streaming\Events\StreamEnd;
use Hypervel\Ai\Streaming\Events\StreamEvent;
use Hypervel\Ai\Streaming\Events\StreamStart;
use Hypervel\Ai\Streaming\Events\TextDelta;
use Hypervel\Ai\Streaming\Events\TextEnd;
use Hypervel\Ai\Streaming\Events\TextStart;
use Hypervel\Ai\Streaming\Events\ToolApprovalRequest;
use Hypervel\Ai\Streaming\Events\ToolCall;
use Hypervel\Ai\Streaming\Events\ToolInputDelta;
use Hypervel\Ai\Streaming\Events\ToolInputError;
use Hypervel\Ai\Streaming\Events\ToolInputStart;
use Hypervel\Ai\Streaming\Events\ToolResult;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Support\Arr;
use Throwable;

use function array_filter;
use function array_key_exists;
use function Hypervel\Ai\ulid;
use function is_string;

/**
 * The Agent User Interaction (AG-UI) protocol.
 *
 * See: https://docs.ag-ui.com/concepts/events
 */
class AgentUserInteractionProtocol extends StreamProtocol
{
    protected int $step = 0;

    protected bool $finished = false;

    /**
     * Whether each tool call whose input is streaming has streamed any arguments, keyed by ID.
     *
     * @var array<string, bool>
     */
    protected array $streamingToolCalls = [];

    protected ?StreamableAgentResponse $response = null;

    /**
     * Create an Agent User Interaction protocol formatter.
     */
    public function __construct(
        protected ?string $threadId = null,
        protected ?string $runId = null,
    ) {
    }

    /**
     * Get the protocol parts that represent the given response's events.
     */
    protected function parts(StreamableAgentResponse $response): Generator
    {
        $this->started = false;
        $this->errored = false;
        $this->finished = false;
        $this->streamingToolCalls = [];
        $this->step = 0;
        $this->response = $response;

        $this->runId ??= $response->invocationId;

        $usage = null;
        $reason = null;
        $provider = null;
        $model = null;

        try {
            foreach ($response as $event) {
                if ($this->finished) {
                    continue;
                }

                if ($event instanceof StreamStart) {
                    $provider = $event->provider;
                    $model = $event->model;

                    if ($this->started) {
                        yield $this->stepFinishedPart();
                        yield $this->startNextStepPart();
                    } else {
                        yield from $this->beginRunParts();
                    }

                    continue;
                }

                // The terminal error event ends the run, so anything the provider streams afterwards is dropped...
                if ($event instanceof Error) {
                    $this->errored = true;
                    $this->finished = true;
                }

                // The run pauses on approvals, so finish it immediately with the outcome the client resumes from...
                if ($event instanceof ToolApprovalRequest) {
                    if (! $this->started) {
                        yield from $this->beginRunParts();
                    }

                    yield $this->stepFinishedPart();

                    yield $this->runFinishedPart([
                        'outcome' => ['type' => 'interrupt', 'interrupts' => $this->interrupts($event)],
                    ]);

                    $this->finished = true;

                    continue;
                }

                // Hold each step's usage and reason for the terminal run finished event...
                if ($event instanceof StreamEnd) {
                    $usage = ($usage ?? new TextUsage)->add($event->usage);
                    $reason = $event->reason;

                    continue;
                }

                foreach ($this->mapEvent($event) as $part) {
                    yield from $this->yieldPart($part);
                }
            }

            if ($this->started && ! $this->errored && ! $this->finished) {
                yield $this->stepFinishedPart();
                yield $this->runFinishedPart($this->completionAttributes($usage, $reason, $provider, $model));
            }
        } catch (Throwable $exception) {
            // Masked error parts are rendered after finally releases the response.
            if (! $this->started && ! Coroutine::causedByCancellation($exception)) {
                $this->threadId ??= $response->conversationId;
            }

            throw $exception;
        } finally {
            $this->response = null;
        }
    }

    /**
     * Get the protocol parts that terminate a stream interrupted by an exception.
     */
    protected function maskedErrorParts(): Generator
    {
        // The interrupt outcome already ended the run, so a trailing error would follow a terminal event...
        if ($this->finished) {
            return;
        }

        // The mismatch message is the one the 409 already returns, so it is safe to surface unmasked...
        if ($this->exception instanceof ApprovalMismatchException) {
            yield from $this->yieldPart([
                'type' => 'RUN_ERROR',
                'message' => $this->exception->getMessage(),
                'code' => 'approval_mismatch',
            ]);

            return;
        }

        yield from $this->yieldPart(['type' => 'RUN_ERROR', 'message' => 'An error occurred.']);
    }

    /**
     * Get the given protocol part, preceded by the run started events when the run has not begun yet.
     *
     * @param array<string, mixed> $part
     *
     * @phpstan-impure Iteration starts the run and changes the protocol state.
     */
    protected function yieldPart(array $part): Generator
    {
        if (! $this->started) {
            yield from $this->beginRunParts();
        }

        yield $part;
    }

    /**
     * Get the events that begin the run and its first step.
     *
     * @phpstan-impure Iteration starts the run and changes the protocol state.
     */
    protected function beginRunParts(): Generator
    {
        $this->started = true;

        // Resolved on first emission so a conversation ID surfaced after streaming begins is still adopted...
        $this->threadId ??= $this->response->conversationId ?? ulid();

        yield [
            'type' => 'RUN_STARTED',
            'threadId' => $this->threadId,
            'runId' => $this->runId,
        ];

        yield $this->startNextStepPart();
    }

    /**
     * Get the event that starts the next step.
     *
     * @return array<string, mixed>
     */
    protected function startNextStepPart(): array
    {
        return ['type' => 'STEP_STARTED', 'stepName' => (string) ++$this->step];
    }

    /**
     * Get the event that finishes the current step.
     *
     * @return array<string, mixed>
     */
    protected function stepFinishedPart(): array
    {
        return ['type' => 'STEP_FINISHED', 'stepName' => (string) $this->step];
    }

    /**
     * Get the event that finishes the run with the given additional attributes.
     *
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    protected function runFinishedPart(array $attributes = []): array
    {
        $messageIds = array_filter([
            'messageId' => $this->response?->assistantMessageId,
            'userMessageId' => $this->response?->userMessageId,
        ]);

        return [
            'type' => 'RUN_FINISHED',
            'threadId' => $this->threadId,
            'runId' => $this->runId,
            ...$messageIds,
            ...$attributes,
            ...($messageIds ? ['metadata' => [...($attributes['metadata'] ?? []), ...$messageIds]] : []),
        ];
    }

    /**
     * Get the run finished attributes that report how the run completed.
     *
     * @return array<string, mixed>
     */
    protected function completionAttributes(?TextUsage $usage, ?string $reason, ?string $provider, ?string $model): array
    {
        return [
            ...($usage !== null ? ['usage' => [Arr::whereNotNull([
                'provider' => $provider,
                'model' => $model,
                'inputTokens' => $usage->inputTokens,
                'outputTokens' => $usage->outputTokens,
                'totalTokens' => $usage->totalTokens(),
                'reasoningTokens' => $usage->reasoningTokens,
                'cachedInputTokens' => $usage->cacheReadInputTokens,
            ])]] : []),
            ...($reason === null ? [] : ['metadata' => ['finishReason' => $reason]]),
        ];
    }

    /**
     * Get the interrupts that represent the given approval request's pending approvals.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function interrupts(ToolApprovalRequest $event): array
    {
        return $event->pendingApprovals
            ->map(fn (PendingApproval $approval): array => AgentUserInteraction::interrupt(
                $approval->id,
                $approval->reason,
                $approval->tool,
                $approval->arguments,
                $approval->inputSchema,
                $approval->data,
            ))
            ->all();
    }

    /**
     * Get the protocol parts that represent the given tool call.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function toolCallParts(ToolCallData $call): array
    {
        if (! array_key_exists($call->id, $this->streamingToolCalls)) {
            return [
                ['type' => 'TOOL_CALL_START', 'toolCallId' => $call->id, 'toolCallName' => $call->name],
                ['type' => 'TOOL_CALL_ARGS', 'toolCallId' => $call->id, 'delta' => $this->json((object) $call->arguments)],
                ['type' => 'TOOL_CALL_END', 'toolCallId' => $call->id],
            ];
        }

        // The start and any streamed arguments were already sent...
        if (Arr::pull($this->streamingToolCalls, $call->id)) {
            return [['type' => 'TOOL_CALL_END', 'toolCallId' => $call->id]];
        }

        return [
            ['type' => 'TOOL_CALL_ARGS', 'toolCallId' => $call->id, 'delta' => $this->json((object) $call->arguments)],
            ['type' => 'TOOL_CALL_END', 'toolCallId' => $call->id],
        ];
    }

    /**
     * Get the protocol parts that start the given tool call as its input begins to stream.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function toolInputStartParts(ToolInputStart $event): array
    {
        $this->streamingToolCalls[$event->toolId] = false;

        return [['type' => 'TOOL_CALL_START', 'toolCallId' => $event->toolId, 'toolCallName' => $event->toolName]];
    }

    /**
     * Get the protocol parts that carry the given fragment of a tool call's input.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function toolInputDeltaParts(ToolInputDelta $event): array
    {
        $this->streamingToolCalls[$event->toolId] = true;

        return [['type' => 'TOOL_CALL_ARGS', 'toolCallId' => $event->toolId, 'delta' => $event->delta]];
    }

    /**
     * Get the protocol parts that end and fail the given tool call, whose input never completed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function toolInputErrorParts(ToolInputError $event): array
    {
        if (! array_key_exists($event->toolId, $this->streamingToolCalls)) {
            return [];
        }

        unset($this->streamingToolCalls[$event->toolId]);

        // The result keeps a client from running a call whose arguments were cut off...
        return [
            ['type' => 'TOOL_CALL_END', 'toolCallId' => $event->toolId],
            [
                'type' => 'TOOL_CALL_RESULT',
                'messageId' => $event->id,
                'toolCallId' => $event->toolId,
                'content' => $event->error,
                'role' => 'tool',
                'metadata' => ['error' => $event->error],
            ],
        ];
    }

    /**
     * Get the protocol parts that represent the given event.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function mapEvent(StreamEvent $event): array
    {
        return match (true) {
            $event instanceof TextStart => [[
                'type' => 'TEXT_MESSAGE_START',
                'messageId' => $event->messageId,
                'role' => 'assistant',
            ]],
            $event instanceof TextDelta => [[
                'type' => 'TEXT_MESSAGE_CONTENT',
                'messageId' => $event->messageId,
                'delta' => $event->delta,
            ]],
            $event instanceof TextEnd => [[
                'type' => 'TEXT_MESSAGE_END',
                'messageId' => $event->messageId,
            ]],
            $event instanceof ReasoningStart => [
                ['type' => 'REASONING_START', 'messageId' => $event->reasoningId],
                ['type' => 'REASONING_MESSAGE_START', 'messageId' => $event->reasoningId, 'role' => 'reasoning'],
            ],
            $event instanceof ReasoningDelta => [[
                'type' => 'REASONING_MESSAGE_CONTENT',
                'messageId' => $event->reasoningId,
                'delta' => $event->delta,
            ]],
            $event instanceof ReasoningEnd => [
                ['type' => 'REASONING_MESSAGE_END', 'messageId' => $event->reasoningId],
                ['type' => 'REASONING_END', 'messageId' => $event->reasoningId],
            ],
            $event instanceof ToolInputStart => $this->toolInputStartParts($event),
            $event instanceof ToolInputDelta => $this->toolInputDeltaParts($event),
            $event instanceof ToolInputError => $this->toolInputErrorParts($event),
            $event instanceof ToolCall => $this->toolCallParts($event->toolCall),
            $event instanceof ToolResult => [$event->preliminary
                ? $this->preliminaryToolResultPart($event)
                : $this->toolResultPart($event)],
            $event instanceof Error => [[
                'type' => 'RUN_ERROR',
                'message' => $event->message,
                'code' => $event->type,
            ]],
            $event instanceof Citation => $this->citationParts($event),
            $event instanceof ProviderToolEvent => [[
                'type' => 'CUSTOM',
                'name' => 'provider-tool',
                'value' => [
                    'provider' => $event->provider,
                    'itemId' => $event->itemId,
                    'type' => $event->type,
                    'data' => $event->data,
                    'status' => $event->status,
                ],
            ]],
            default => [],
        };
    }

    /**
     * Get the protocol part for a tool still producing its output, which AG-UI has no tool result for.
     *
     * @return array<string, mixed>
     */
    protected function preliminaryToolResultPart(ToolResult $event): array
    {
        return [
            'type' => 'ACTIVITY_SNAPSHOT',
            'messageId' => $event->toolResult->id,
            'activityType' => 'TOOL_OUTPUT',
            'content' => [
                'toolName' => $event->toolResult->name,
                'output' => $event->toolResult->result,
            ],
        ];
    }

    /**
     * Get the protocol part that represents the given tool result event.
     *
     * @return array<string, mixed>
     */
    protected function toolResultPart(ToolResult $event): array
    {
        $content = $this->toolResultContent($event);
        $metadata = Arr::whereNotNull([
            'error' => $event->successful ? null : $content,
            'denied' => $event->denied ?: null,
            // Unlike upstream, the data a tool returned for the client is sent to AG-UI clients too...
            'data' => $event->toolResult->data,
        ]);

        return [
            'type' => 'TOOL_CALL_RESULT',
            'messageId' => $event->toolResult->resultId ?? $event->id,
            'toolCallId' => $event->toolResult->id,
            'content' => $content,
            'role' => 'tool',
            // Reported as metadata because the AG-UI tool result event has no outcome field of its own...
            ...($metadata === [] ? [] : ['metadata' => $metadata]),
        ];
    }

    /**
     * Get the protocol parts that represent the given citation event.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function citationParts(Citation $event): array
    {
        return match (true) {
            $event->citation instanceof UrlCitation => [[
                'type' => 'CUSTOM',
                'name' => 'citation',
                'value' => Arr::whereNotNull([
                    'url' => $event->citation->url,
                    'title' => $event->citation->title,
                ]),
            ]],
            default => [],
        };
    }

    /**
     * Get the tool message content for the given tool result event.
     */
    protected function toolResultContent(ToolResult $event): string
    {
        if (! $event->successful) {
            return $event->error ?? 'The tool call failed.';
        }

        return is_string($event->toolResult->result)
            ? $event->toolResult->result
            : $this->json($event->toolResult->result);
    }
}
