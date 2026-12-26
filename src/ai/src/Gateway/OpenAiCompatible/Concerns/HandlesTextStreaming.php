<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\OpenAiCompatible\Concerns;

use Generator;
use Hypervel\Ai\Gateway\Concerns\StreamsToolInput;
use Hypervel\Ai\Gateway\StepResponse;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\Data\FinishReason;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\Data\ToolCall;
use Hypervel\Ai\Streaming\Events\Error;
use Hypervel\Ai\Streaming\Events\ReasoningDelta;
use Hypervel\Ai\Streaming\Events\ReasoningEnd;
use Hypervel\Ai\Streaming\Events\ReasoningStart;
use Hypervel\Ai\Streaming\Events\StreamEvent;
use Hypervel\Ai\Streaming\Events\StreamStart;
use Hypervel\Ai\Streaming\Events\TextDelta;
use Hypervel\Ai\Streaming\Events\TextEnd;
use Hypervel\Ai\Streaming\Events\TextStart;
use Hypervel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Hypervel\Support\Str;
use Psr\Http\Message\StreamInterface;

use function array_find_key;
use function array_key_last;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function json_decode;
use function strtolower;
use function time;

trait HandlesTextStreaming
{
    use StreamsToolInput;

    /**
     * Process a Chat Completions streaming response for a single turn and yield Hypervel stream events.
     *
     * @return Generator<int, StreamEvent, mixed, null|StepResponse>
     */
    protected function processTextStream(
        string $invocationId,
        Provider $provider,
        string $model,
        StreamInterface $streamBody,
    ): Generator {
        $messageId = $this->generateEventId();
        $reasoningId = null;
        $streamStartEmitted = false;
        $textStartEmitted = false;
        $currentText = '';
        $currentReasoning = '';
        $reasoningField = 'reasoning';
        $toolCalls = [];
        $pendingToolCalls = [];
        $usage = null;
        $finishReason = null;
        $responseModel = $model;

        foreach ($this->parseServerSentEvents($streamBody) as $data) {
            if (isset($data['error'])) {
                yield (new Error(
                    $this->generateEventId(),
                    (string) ($data['error']['code'] ?? 'unknown_error'),
                    $data['error']['message'] ?? 'Unknown error',
                    false,
                    time(),
                    usage: $usage,
                ))->withInvocationId($invocationId);

                return null;
            }

            $choice = $data['choices'][0] ?? null;

            if (! $choice) {
                if (isset($data['usage'])) {
                    $usage = $this->recordStreamUsage($streamBody, $this->extractUsage($data));
                }

                continue;
            }

            $delta = $choice['delta'] ?? [];

            if (! $streamStartEmitted) {
                $streamStartEmitted = true;
                $responseModel = $data['model'] ?? $model;

                yield (new StreamStart(
                    $this->generateEventId(),
                    $provider->name(),
                    $data['model'] ?? $model,
                    time(),
                ))->withInvocationId($invocationId);
            }

            $reasoning = $delta['reasoning_content'] ?? $delta['reasoning'] ?? '';

            if ($reasoning !== '') {
                $reasoningField = isset($delta['reasoning_content']) ? 'reasoning_content' : 'reasoning';
                $currentReasoning .= $reasoning;

                if ($reasoningId === null) {
                    $reasoningId = $this->generateEventId();

                    yield (new ReasoningStart(
                        $this->generateEventId(),
                        $reasoningId,
                        time(),
                    ))->withInvocationId($invocationId);
                }

                yield (new ReasoningDelta(
                    $this->generateEventId(),
                    $reasoningId,
                    $reasoning,
                    time(),
                ))->withInvocationId($invocationId);
            }

            if ($reasoningId !== null && ((isset($delta['content']) && $delta['content'] !== '') || isset($delta['tool_calls']))) {
                yield (new ReasoningEnd(
                    $this->generateEventId(),
                    $reasoningId,
                    time(),
                ))->withInvocationId($invocationId);

                $reasoningId = null;
            }

            if (isset($delta['content']) && $delta['content'] !== '') {
                if (! $textStartEmitted) {
                    $textStartEmitted = true;

                    yield (new TextStart(
                        $this->generateEventId(),
                        $messageId,
                        time(),
                    ))->withInvocationId($invocationId);
                }

                $currentText .= $delta['content'];

                yield (new TextDelta(
                    $this->generateEventId(),
                    $messageId,
                    $delta['content'],
                    time(),
                ))->withInvocationId($invocationId);
            }

            if (isset($delta['tool_calls'])) {
                foreach ($delta['tool_calls'] as $tcDelta) {
                    $idx = $tcDelta['index'] ?? $this->inferToolCallIndex($pendingToolCalls, $tcDelta);

                    if (! isset($pendingToolCalls[$idx])) {
                        $pendingToolCalls[$idx] = [
                            'id' => $tcDelta['id'] ?? '',
                            'name' => $tcDelta['function']['name'] ?? '',
                            'arguments' => '',
                        ];

                        yield from $this->toolInputStart($invocationId, $pendingToolCalls[$idx]['id'], $pendingToolCalls[$idx]['name']);
                    }

                    if (isset($tcDelta['function']['arguments'])) {
                        $pendingToolCalls[$idx]['arguments'] .= $tcDelta['function']['arguments'];

                        yield from $this->toolInputDelta($invocationId, $pendingToolCalls[$idx]['id'], $pendingToolCalls[$idx]['name'], (string) $tcDelta['function']['arguments']);
                    }
                }
            }

            if (isset($choice['finish_reason'])) {
                $finishReason = $choice['finish_reason'];
            }

            if (isset($data['usage'])) {
                $usage = $this->recordStreamUsage($streamBody, $this->extractUsage($data));
            }
        }

        // A closed connection does not establish that the provider finished its response.
        if ($finishReason === null) {
            yield (new Error(
                $this->generateEventId(),
                'incomplete_stream',
                'The provider stream ended before the response was complete.',
                false,
                time(),
                usage: $usage,
            ))->withInvocationId($invocationId);

            return null;
        }

        if ($reasoningId !== null) {
            yield (new ReasoningEnd(
                $this->generateEventId(),
                $reasoningId,
                time(),
            ))->withInvocationId($invocationId);
        }

        if ($textStartEmitted) {
            yield (new TextEnd(
                $this->generateEventId(),
                $messageId,
                time(),
            ))->withInvocationId($invocationId);
        }

        // Some servers finish a tool turn with "stop" rather than "tool_calls".
        if (filled($pendingToolCalls) && in_array($finishReason, ['tool_calls', 'stop'], true)) {
            $toolCalls = $this->mapStreamToolCalls($pendingToolCalls);

            foreach ($toolCalls as $toolCall) {
                yield (new ToolCallEvent(
                    $this->generateEventId(),
                    $toolCall,
                    time(),
                ))->withInvocationId($invocationId);
            }
        }

        return new StepResponse(
            text: $currentText,
            toolCalls: $toolCalls,
            finishReason: $toolCalls !== []
                ? FinishReason::ToolCalls
                : $this->extractFinishReason(['finish_reason' => $finishReason]),
            usage: $usage ?? new TextUsage(0, 0),
            meta: new Meta($provider->name(), $responseModel),
            replayBlocks: $currentReasoning === '' ? [] : [['type' => 'reasoning', $reasoningField => $currentReasoning]],
        );
    }

    /**
     * Infer a tool call delta's index for servers that omit it: a new id, or a second name, starts a new call.
     *
     * @param array<int, array{id: string, name: string, arguments: string}> $pendingToolCalls
     * @param array<string, mixed> $tcDelta
     */
    protected function inferToolCallIndex(array $pendingToolCalls, array $tcDelta): int
    {
        // Unlike upstream, a known id continues its own call rather than only the last one, so interleaved
        // fragments of parallel calls are not merged into the wrong call or split into a new one.
        if (isset($tcDelta['id'])) {
            return array_find_key($pendingToolCalls, fn (array $toolCall): bool => $toolCall['id'] === $tcDelta['id'])
                ?? count($pendingToolCalls);
        }

        $lastIndex = array_key_last($pendingToolCalls);

        $startsNewCall = $lastIndex === null || (isset($tcDelta['function']['name']) && $pendingToolCalls[$lastIndex]['name'] !== '');

        return $startsNewCall ? count($pendingToolCalls) : $lastIndex;
    }

    /**
     * Map raw streaming tool call data to ToolCall DTOs.
     *
     * @param array<int, array{id: string, name: string, arguments: string}> $toolCalls
     * @return array<ToolCall>
     */
    protected function mapStreamToolCalls(array $toolCalls): array
    {
        return array_map(fn (array $toolCall): ToolCall => new ToolCall(
            $toolCall['id'] ?? '',
            $toolCall['name'] ?? '',
            json_decode($toolCall['arguments'] ?? '{}', true) ?? [],
            $toolCall['id'] ?? null,
        ), array_values($toolCalls));
    }

    /**
     * Generate a lowercase UUID v7 for use as a stream event ID.
     */
    protected function generateEventId(): string
    {
        return strtolower((string) Str::uuid7());
    }
}
