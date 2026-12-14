<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\Bedrock;

use Hypervel\Ai\Attributes\CacheInstructions;
use Hypervel\Ai\Attributes\CacheMessages;
use Hypervel\Ai\Attributes\CacheToolDefinitions;
use Hypervel\Ai\Gateway\TextGenerationLoop;
use Hypervel\Ai\Gateway\TextGenerationOptions;
use Hypervel\Ai\Messages\AssistantMessage;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Tests\Ai\Fixtures\Agents\PromptCacheAgent;
use Hypervel\Tests\Ai\Fixtures\BedrockHelpers;
use Hypervel\Tests\Ai\Fixtures\Tools\FixedNumberGenerator;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_filter;
use function array_keys;
use function end;

class PromptCacheTest extends TestCase
{
    use BedrockHelpers;

    public function testCacheInstructionsAttributeAppendsACachePoint(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheInstructions] class extends PromptCacheAgent {})
        );

        $this->assertSame([
            ['text' => 'You are a helpful assistant.'],
            ['cachePoint' => ['type' => 'default']],
        ], $parameters['system']);
    }

    public function testCacheToolDefinitionsAttributeAppendsACachePointToToolConfig(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheToolDefinitions] class extends PromptCacheAgent {}),
            [new FixedNumberGenerator],
        );

        $this->assertSame([['text' => 'You are a helpful assistant.']], $parameters['system']);
        $this->assertSame(['cachePoint' => ['type' => 'default']], end($parameters['toolConfig']['tools']));
    }

    public function testAnAgentWithoutCacheAttributesAddsNoCachePoints(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new PromptCacheAgent),
            [new FixedNumberGenerator],
        );

        $this->assertSame([['text' => 'You are a helpful assistant.']], $parameters['system']);
        foreach ($parameters['toolConfig']['tools'] as $tool) {
            $this->assertArrayHasKey('toolSpec', $tool);
        }
    }

    public function testRequestedTtlIsAddedToBedrockCachePoint(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheInstructions('1h')] class extends PromptCacheAgent {})
        );

        $this->assertSame([
            ['text' => 'You are a helpful assistant.'],
            ['cachePoint' => ['type' => 'default', 'ttl' => '1h']],
        ], $parameters['system']);
    }

    public function testLongerInstructionsTtlRequiresToolsCacheToUseSameTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheInstructions('1h')] #[CacheToolDefinitions('5m')] class extends PromptCacheAgent {}),
            [new FixedNumberGenerator],
        );
    }

    #[DataProvider('absentCacheTargets')]
    public function testCacheOrderIgnoresTargetsAbsentFromTheRequest(bool $withInstructions, bool $withTools): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheInstructions('1h')] #[CacheToolDefinitions] class extends PromptCacheAgent {}),
            $withTools ? [new FixedNumberGenerator] : [],
            $withInstructions ? 'Instructions' : null,
        );

        if ($withInstructions) {
            $this->assertSame(['cachePoint' => ['type' => 'default', 'ttl' => '1h']], end($parameters['system']));
        } else {
            $this->assertArrayNotHasKey('system', $parameters);
        }

        if ($withTools) {
            $this->assertSame(['cachePoint' => ['type' => 'default']], end($parameters['toolConfig']['tools']));
        } else {
            $this->assertArrayNotHasKey('toolConfig', $parameters);
        }
    }

    /**
     * Cover instruction and tool cache attributes without both request targets.
     */
    public static function absentCacheTargets(): array
    {
        return ['instructions only' => [true, false], 'tools only' => [false, true]];
    }

    public function testCachePointsSurviveProviderOptionsThatOverrideSameKeys(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheInstructions] class(options: ['system' => [['text' => 'Overridden instructions.']]]) extends PromptCacheAgent {}),
        );

        $this->assertSame([
            ['text' => 'Overridden instructions.'],
            ['cachePoint' => ['type' => 'default']],
        ], $parameters['system']);
    }

    public function testToolsTargetIsANoOpWithoutToolConfig(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheToolDefinitions] class(withTools: false) extends PromptCacheAgent {}),
        );

        $this->assertArrayNotHasKey('toolConfig', $parameters);
    }

    public function testCacheMessagesAttributeAppendsACachePointAfterTheLastMessage(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheMessages] class extends PromptCacheAgent {}),
            messages: [new UserMessage('Hi'), new AssistantMessage('Hello'), new UserMessage('How are you?')],
        );

        $this->assertSame([['text' => 'Hi']], $parameters['messages'][0]['content']);
        $this->assertSame([
            ['text' => 'How are you?'],
            ['cachePoint' => ['type' => 'default']],
        ], end($parameters['messages'])['content']);
    }

    public function testTheMessagesCachePointUsesItsOwnTtl(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheInstructions('1h')] #[CacheMessages('5m')] class extends PromptCacheAgent {}),
            messages: [new UserMessage('Hi')],
        );

        $this->assertSame([
            ['text' => 'Hi'],
            ['cachePoint' => ['type' => 'default', 'ttl' => '5m']],
        ], end($parameters['messages'])['content']);
    }

    #[DataProvider('shortLivedEarlierCaches')]
    public function testAOneHourMessagesCacheRequiresEarlierCachesToUseTheSameTtl(PromptCacheAgent $agent): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A one-hour messages cache requires the instructions and tool definitions caches to also use a one-hour TTL.');

        $this->capturedConverseParameters(
            TextGenerationOptions::forAgent($agent),
            [new FixedNumberGenerator],
            messages: [new UserMessage('Hi')],
        );
    }

    /**
     * Return agents combining a one-hour messages cache with a shorter earlier cache.
     */
    public static function shortLivedEarlierCaches(): array
    {
        return [
            'instructions' => [new #[CacheInstructions('5m')] #[CacheMessages('1h')] class extends PromptCacheAgent {}],
            'tool definitions' => [new #[CacheToolDefinitions('5m')] #[CacheMessages('1h')] class extends PromptCacheAgent {}],
        ];
    }

    public function testAOneHourMessagesCacheIsNotValidatedWhenAutomaticCachingReplacesIt(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheInstructions('5m')] #[CacheMessages('1h')] class(options: ['additionalModelRequestFields' => ['cache_control' => ['type' => 'ephemeral']]]) extends PromptCacheAgent {}),
            messages: [new UserMessage('Hi')],
        );

        $this->assertSame([['text' => 'Hi']], end($parameters['messages'])['content']);
    }

    public function testNoCachePointIsAddedToALastMessageWithoutContent(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheMessages] class extends PromptCacheAgent {}),
            messages: [new UserMessage('Hi'), new AssistantMessage('')],
        );

        $this->assertSame([], end($parameters['messages'])['content']);
    }

    public function testAnAgentWithoutTheMessagesAttributeAddsNoMessageCachePoint(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheInstructions] class extends PromptCacheAgent {}),
            messages: [new UserMessage('Hi')],
        );

        $this->assertSame([['text' => 'Hi']], end($parameters['messages'])['content']);
    }

    public function testTheMessagesCachePointMovesToTheLastMessageOnEveryStep(): void
    {
        $requests = [];

        $client = $this->fakeBedrockConverseSequence([
            [
                'output' => ['message' => ['content' => [['toolUse' => ['toolUseId' => 't1', 'name' => 'FixedNumberGenerator', 'input' => []]]]]],
                'usage' => ['inputTokens' => 7, 'outputTokens' => 3],
                'stopReason' => 'tool_use',
            ],
            [
                'output' => ['message' => ['content' => [['text' => 'Done']]]],
                'usage' => ['inputTokens' => 7, 'outputTokens' => 5],
                'stopReason' => 'end_turn',
            ],
        ], $requests);

        (new TextGenerationLoop($this->gatewayWithClient($client)))->generate(
            $this->bedrockProvider(),
            'anthropic.claude-opus-4-7-v1:0',
            null,
            messages: [new UserMessage('Generate a number')],
            tools: [new FixedNumberGenerator],
            options: TextGenerationOptions::forAgent(new #[CacheMessages] class extends PromptCacheAgent {}),
        );

        $cachedMessages = fn (array $request): array => array_keys(array_filter(
            $request['messages'],
            fn (array $message): bool => collect($message['content'])->contains(fn (array $block): bool => isset($block['cachePoint'])),
        ));

        $this->assertCount(2, $requests);
        $this->assertSame([0], $cachedMessages($requests[0]));
        $this->assertSame([2], $cachedMessages($requests[1]));
        $this->assertArrayHasKey('toolResult', end($requests[1]['messages'])['content'][0]);
    }

    public function testAutomaticCachingThroughProviderOptionsReplacesTheMessagesCachePoint(): void
    {
        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent(new #[CacheMessages] class(options: ['additionalModelRequestFields' => ['cache_control' => ['type' => 'ephemeral']]]) extends PromptCacheAgent {}),
            messages: [new UserMessage('Hi')],
        );

        $this->assertSame([['text' => 'Hi']], end($parameters['messages'])['content']);
        $this->assertSame(['type' => 'ephemeral'], $parameters['additionalModelRequestFields']['cache_control']);
    }

    public function testAOneHourAutomaticCacheOverrideRequiresEmittedEarlierCachesToUseTheSameTtl(): void
    {
        $agent = new #[CacheInstructions('5m')] class(options: ['additionalModelRequestFields' => ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']]]) extends PromptCacheAgent {};

        $parameters = $this->capturedConverseParameters(
            TextGenerationOptions::forAgent($agent),
            instructions: null,
            messages: [new UserMessage('Hi')],
        );

        $this->assertSame(['type' => 'ephemeral', 'ttl' => '1h'], $parameters['additionalModelRequestFields']['cache_control']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A one-hour automatic cache requires all explicit cache breakpoints to also use a one-hour TTL.');

        $this->capturedConverseParameters(
            TextGenerationOptions::forAgent($agent),
            messages: [new UserMessage('Hi')],
        );
    }
}
