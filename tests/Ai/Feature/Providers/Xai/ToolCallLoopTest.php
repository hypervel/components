<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\Xai;

use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\Fixtures\Agents\ToolUsingAgent;
use Hypervel\Tests\Ai\Fixtures\XaiHelpers;
use Hypervel\Tests\Ai\TestCase;

use function count;
use function json_decode;
use function uniqid;

class ToolCallLoopTest extends TestCase
{
    use XaiHelpers;

    /**
     * Configure the xAI provider.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('ai.providers.xai.key', 'test-key');
    }

    public function testToolCallsTriggerFollowUpRequest(): void
    {
        Http::fake([
            '*' => Http::sequence([
                $this->fakeToolCallResponse(),
                $this->fakeTextResponse('The number is 72019'),
            ]),
        ]);

        $response = (new ToolUsingAgent(fixed: true))->prompt(
            'Generate a random number',
            provider: 'xai',
        );

        $recorded = Http::recorded();

        $this->assertCount(2, $recorded);

        $followUpBody = json_decode((string) $recorded[1][0]->body(), true);

        $this->assertArrayHasKey('previous_response_id', $followUpBody);

        $hasToolOutput = false;

        foreach ($followUpBody['input'] as $item) {
            if (($item['type'] ?? '') === 'function_call_output') {
                $hasToolOutput = true;
            }
        }

        $this->assertTrue($hasToolOutput, 'Follow-up request should include function_call_output');
    }

    public function testToolCallsFollowedByAMessageStillTriggerFollowUpRequest(): void
    {
        Http::fake([
            '*' => Http::sequence([
                Http::response([
                    'id' => 'resp_1',
                    'status' => 'completed',
                    'model' => 'grok-4',
                    'output' => [
                        ['type' => 'function_call', 'status' => 'completed', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}'],
                        ['type' => 'message', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Checking.']]],
                    ],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ]),
                $this->fakeTextResponse('The number is 72019'),
            ]),
        ]);

        $response = (new ToolUsingAgent(fixed: true))->prompt('Generate a random number', provider: 'xai');

        $this->assertSame('The number is 72019', $response->text);
        Http::assertSentCount(2);
    }

    public function testIncompleteFunctionCallsAreSkippedAlongsideCompletedCalls(): void
    {
        Http::fake([
            '*' => Http::sequence([
                Http::response([
                    'id' => 'resp_1',
                    'status' => 'completed',
                    'model' => 'grok-4',
                    'output' => [
                        ['type' => 'function_call', 'status' => 'completed', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}'],
                        ['type' => 'function_call', 'status' => 'incomplete', 'id' => 'fc_2', 'call_id' => 'call_2', 'name' => 'FixedNumberGenerator', 'arguments' => '{"broken'],
                    ],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ]),
                $this->fakeTextResponse('The number is 72019'),
            ]),
        ]);

        $response = (new ToolUsingAgent(fixed: true))->prompt('Generate a random number', provider: 'xai');

        $this->assertSame('The number is 72019', $response->text);
        $this->assertCount(1, $response->steps[0]->toolCalls);
        $this->assertSame('call_1', $response->steps[0]->toolCalls[0]->resultId);

        $followUpBody = json_decode((string) Http::recorded()[1][0]->body(), true);
        $toolOutputs = collect($followUpBody['input'])->where('type', 'function_call_output')->values();

        $this->assertCount(1, $toolOutputs);
        $this->assertSame('call_1', $toolOutputs[0]['call_id']);
    }

    public function testMaxStepsLimitsToolCallDepth(): void
    {
        Http::fake([
            '*' => Http::sequence([
                $this->fakeToolCallResponse('FixedNumberGenerator', 'call_' . uniqid()),
                $this->fakeToolCallResponse('FixedNumberGenerator', 'call_' . uniqid()),
                $this->fakeToolCallResponse('FixedNumberGenerator', 'call_' . uniqid()),
                $this->fakeTextResponse('Done'),
            ]),
        ]);

        $response = (new ToolUsingAgent(fixed: true))->prompt(
            'Generate numbers',
            provider: 'xai',
        );

        $recorded = Http::recorded();

        $this->assertLessThanOrEqual(3, count($recorded));
    }

    public function testFollowUpRequestPreservesTools(): void
    {
        Http::fake([
            '*' => Http::sequence([
                $this->fakeToolCallResponse(),
                $this->fakeTextResponse('The number is 72019'),
            ]),
        ]);

        (new ToolUsingAgent(fixed: true))->prompt(
            'Generate a number',
            provider: 'xai',
        );

        $recorded = Http::recorded();

        $followUpBody = json_decode((string) $recorded[1][0]->body(), true);

        $this->assertArrayHasKey('tools', $followUpBody);
        $this->assertNotEmpty($followUpBody['tools']);
    }
}
