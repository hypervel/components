<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\OpenRouter;

use Hypervel\Ai\Attributes\CacheInstructions;
use Hypervel\Ai\Attributes\CacheMessages;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Client\Request;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\Fixtures\Agents\PromptCacheAgent;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;

use function Hypervel\Tests\Ai\Fixtures\fakeOpenRouterResponse;

require_once __DIR__ . '/../../../Fixtures/helpers.php';

class PromptCacheTest extends TestCase
{
    /**
     * Configure the OpenRouter test provider.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('ai.providers.openrouter.key', 'test-key');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => fakeOpenRouterResponse('Hello')]);
    }

    public function testCacheInstructionsAttributeConvertsTheSystemMessageToACachedBlock(): void
    {
        (new #[CacheInstructions] class(withTools: false) extends PromptCacheAgent {})->prompt('Hi', provider: 'openrouter');

        Http::assertSent(function (Request $request): bool {
            return $request->data()['messages'][0] === [
                'role' => 'system',
                'content' => [[
                    'type' => 'text',
                    'text' => 'You are a helpful assistant that generates numbers.',
                    'cache_control' => ['type' => 'ephemeral'],
                ]],
            ];
        });
    }

    public function testARequestedTtlIsAddedToTheCacheControl(): void
    {
        (new #[CacheInstructions('1h')] class(withTools: false) extends PromptCacheAgent {})->prompt('Hi', provider: 'openrouter');

        Http::assertSent(function (Request $request): bool {
            return $request->data()['messages'][0]['content'][0]['cache_control'] === ['type' => 'ephemeral', 'ttl' => '1h'];
        });
    }

    public function testAnAgentWithoutTheAttributeKeepsThePlainSystemMessage(): void
    {
        (new PromptCacheAgent(withTools: false))->prompt('Hi', provider: 'openrouter');

        Http::assertSent(function (Request $request): bool {
            return $request->data()['messages'][0] === [
                'role' => 'system',
                'content' => 'You are a helpful assistant that generates numbers.',
            ];
        });
    }

    public function testTheBreakpointSurvivesProviderOptionsThatOverrideTheMessages(): void
    {
        $messages = [
            ['role' => 'system', 'content' => [
                ['type' => 'text', 'text' => 'Static.'],
                ['type' => 'text', 'text' => 'Overridden.'],
            ]],
            ['role' => 'user', 'content' => 'Hi'],
        ];
        $agent = new #[CacheInstructions] class(withTools: false, options: ['messages' => $messages]) extends PromptCacheAgent {};
        $agent->prompt('Hi', provider: 'openrouter');

        Http::assertSent(function (Request $request): bool {
            $system = $request->data()['messages'][0]['content'];

            return ! isset($system[0]['cache_control'])
                && $system[1]['cache_control'] === ['type' => 'ephemeral'];
        });
    }

    public function testCacheMessagesAttributeEnablesAutomaticCaching(): void
    {
        (new #[CacheInstructions('1h')] #[CacheMessages('5m')] class(withTools: false) extends PromptCacheAgent {})->prompt('Hi', provider: 'openrouter');

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return $body['cache_control'] === ['type' => 'ephemeral', 'ttl' => '5m']
                && $body['messages'][0]['content'][0]['cache_control'] === ['type' => 'ephemeral', 'ttl' => '1h'];
        });
    }

    public function testAnAutomaticCacheFromProviderOptionsTakesPrecedenceOverTheMessagesAttribute(): void
    {
        (new #[CacheInstructions('5m')] #[CacheMessages('1h')] class(withTools: false, options: ['cache_control' => ['type' => 'ephemeral']]) extends PromptCacheAgent {})->prompt('Hi', provider: 'openrouter');

        Http::assertSent(fn (Request $request): bool => $request->data()['cache_control'] === ['type' => 'ephemeral']);
    }

    public function testAOneHourMessagesCacheRequiresTheInstructionsCacheToUseTheSameTtl(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A one-hour messages cache requires the instructions cache to also use a one-hour TTL.');

        (new #[CacheInstructions('5m')] #[CacheMessages('1h')] class(withTools: false) extends PromptCacheAgent {})->prompt('Hi', provider: 'openrouter');
    }

    public function testAOneHourAutomaticCacheOverrideRequiresEmittedInstructionsCacheToUseTheSameTtl(): void
    {
        (new #[CacheInstructions('5m')] class(withTools: false, options: ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']]) extends PromptCacheAgent {
            /**
             * Return empty instructions so no system breakpoint is emitted.
             */
            public function instructions(): string
            {
                return '';
            }
        })->prompt('Hi', provider: 'openrouter');

        Http::assertSent(fn (Request $request): bool => $request->data()['cache_control'] === ['type' => 'ephemeral', 'ttl' => '1h']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A one-hour automatic cache requires all explicit cache breakpoints to also use a one-hour TTL.');

        (new #[CacheInstructions('5m')] class(withTools: false, options: ['cache_control' => ['type' => 'ephemeral', 'ttl' => '1h']]) extends PromptCacheAgent {})->prompt('Hi', provider: 'openrouter');
    }
}
