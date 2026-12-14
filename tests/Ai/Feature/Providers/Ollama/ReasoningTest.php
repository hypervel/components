<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\Ollama;

use Hypervel\Ai\Streaming\Events\ReasoningDelta;
use Hypervel\Ai\Streaming\Events\ReasoningEnd;
use Hypervel\Ai\Streaming\Events\ReasoningStart;
use Hypervel\Ai\Streaming\Events\TextDelta;
use Hypervel\Ai\Streaming\Events\TextStart;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\Fixtures\Agents\AssistantAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\MultiStepToolAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\ToolUsingAgent;
use Hypervel\Tests\Ai\Fixtures\OllamaHelpers;
use Hypervel\Tests\Ai\TestCase;

use function json_decode;

class ReasoningTest extends TestCase
{
    use OllamaHelpers;

    public function testPromptReadsTheThinkingOffTheResponse(): void
    {
        Http::fake(['*' => Http::response([
            'model' => 'deepseek-r1:8b',
            'message' => [
                'role' => 'assistant',
                'thinking' => 'Let me think...',
                'content' => 'Hello',
            ],
            'done_reason' => 'stop',
            'done' => true,
            'prompt_eval_count' => 1,
            'eval_count' => 1,
        ])]);

        $response = (new AssistantAgent)->prompt('Hi', provider: 'ollama');

        $this->assertSame('Let me think...', $response->reasoning);
        $this->assertSame('Hello', $response->text);
    }

    public function testStreamingEmitsReasoningEventsBeforeTheText(): void
    {
        Http::fake(['*' => Http::response($this->ndjsonPayload([
            ['model' => 'deepseek-r1:8b', 'message' => ['role' => 'assistant', 'thinking' => 'Let me '], 'done' => false],
            ['model' => 'deepseek-r1:8b', 'message' => ['role' => 'assistant', 'thinking' => 'think...'], 'done' => false],
            $this->chatChunk('Hello'),
            $this->chatChunk('', done: true, doneReason: 'stop', usage: ['prompt_eval_count' => 1, 'eval_count' => 1]),
        ]))]);

        $events = $this->collectStreamEvents();

        $this->assertInstanceOf(ReasoningStart::class, $events[1]);
        $this->assertInstanceOf(ReasoningDelta::class, $events[2]);
        $this->assertSame('Let me ', $events[2]->delta);
        $this->assertInstanceOf(ReasoningDelta::class, $events[3]);
        $this->assertSame('think...', $events[3]->delta);
        $this->assertInstanceOf(ReasoningEnd::class, $events[4]);
        $this->assertInstanceOf(TextStart::class, $events[5]);
        $this->assertInstanceOf(TextDelta::class, $events[6]);
        $this->assertSame('Hello', $events[6]->delta);
        $this->assertSame('Let me think...', ReasoningDelta::combine($events));
    }

    public function testPromptSendsAToolStepsThinkingBackWithItsToolCall(): void
    {
        Http::fake(['*' => Http::sequence([
            Http::response([
                'model' => 'qwen3.5:9b',
                'message' => [
                    'role' => 'assistant',
                    'thinking' => 'I should generate a number first.',
                    'content' => '',
                    'tool_calls' => [['function' => ['name' => 'FixedNumberGenerator', 'arguments' => (object) []]]],
                ],
                'done_reason' => 'stop',
                'done' => true,
                'prompt_eval_count' => 10,
                'eval_count' => 5,
            ]),
            $this->fakeTextResponse('The number is 72019'),
        ])]);

        (new ToolUsingAgent(fixed: true))->prompt('Generate a number', provider: 'ollama');

        $followUp = json_decode((string) Http::recorded()[1][0]->body(), true);

        $this->assertSame([
            'role' => 'assistant',
            'content' => '',
            'tool_calls' => [['function' => ['name' => 'FixedNumberGenerator', 'arguments' => []]]],
            'thinking' => 'I should generate a number first.',
        ], collect($followUp['messages'])->firstWhere('role', 'assistant'));
    }

    public function testPromptSendsNoThinkingBackForAToolStepThatDidNotThink(): void
    {
        Http::fake(['*' => Http::sequence([
            $this->fakeToolCallResponse(),
            $this->fakeTextResponse('The number is 72019'),
        ])]);

        (new ToolUsingAgent(fixed: true))->prompt('Generate a number', provider: 'ollama');

        $followUp = json_decode((string) Http::recorded()[1][0]->body(), true);

        $this->assertArrayNotHasKey('thinking', collect($followUp['messages'])->firstWhere('role', 'assistant'));
    }

    public function testStreamSendsAToolStepsThinkingBackWithItsToolCall(): void
    {
        Http::fake(['*' => Http::sequence([
            Http::response($this->ndjsonPayload([
                ['model' => 'qwen3.5:9b', 'message' => ['role' => 'assistant', 'thinking' => 'I should generate '], 'done' => false],
                ['model' => 'qwen3.5:9b', 'message' => ['role' => 'assistant', 'thinking' => 'a number first.'], 'done' => false],
                $this->chatChunkWithToolCalls([['function' => ['name' => 'FixedNumberGenerator', 'arguments' => (object) []]]]),
            ])),
            Http::response($this->ndjsonPayload([
                $this->chatChunk('The number is 72019'),
                $this->chatChunk('', done: true, doneReason: 'stop', usage: ['prompt_eval_count' => 1, 'eval_count' => 1]),
            ])),
        ])]);

        $this->collectStreamEvents(new MultiStepToolAgent);

        $followUp = json_decode((string) Http::recorded()[1][0]->body(), true);

        $this->assertSame('I should generate a number first.', collect($followUp['messages'])->firstWhere('role', 'assistant')['thinking'] ?? null);
    }
}
