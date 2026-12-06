<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\Anthropic;

use Closure;
use Hypervel\Ai\Attributes\TopP;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\HasStructuredOutput;
use Hypervel\Ai\Gateway\StepResult;
use Hypervel\Ai\PendingStep;
use Hypervel\Ai\Promptable;
use Hypervel\Ai\ToolChoice;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\Fixtures\Agents\AssistantAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\AttributeAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\AttributeToolChoiceAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\ConstrainedStructuredAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\StructuredAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\StructuredWithThinkingAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\ThinkingToolChoiceAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\ToolChoiceAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\ToolUsingAgent;
use Hypervel\Tests\Ai\Fixtures\AnthropicHelpers;
use Hypervel\Tests\Ai\Fixtures\Tools\NamedTool;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_intersect_key;
use function array_key_exists;
use function count;
use function is_string;
use function str_contains;

class RequestMappingTest extends TestCase
{
    use AnthropicHelpers;

    public function testRequestIncludesModelAndMessages(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse('Hypervel is great'),
        ]);

        (new AssistantAgent)->prompt(
            'What is Hypervel?',
            provider: 'anthropic',
            model: 'claude-sonnet-4-6',
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $body['model'] === 'claude-sonnet-4-6'
                && $body['messages'][0]['role'] === 'user'
                && $body['messages'][0]['content'][0]['text'] === 'What is Hypervel?';
        });
    }

    public function testSystemInstructionsAreSentAsTopLevelSystemField(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent)->prompt(
            'Hi',
            provider: 'anthropic',
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return isset($body['system'])
                && is_string($body['system'])
                && str_contains($body['system'], 'helpful');
        });
    }

    public function testMaxTokensDefaultsTo64000(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent)->prompt(
            'Hi',
            provider: 'anthropic',
        );

        Http::assertSent(fn ($request): bool => $request->data()['max_tokens'] === 64000);
    }

    #[DataProvider('samplingModels')]
    public function testOnlyTemperatureIsSentWhenTemperatureAndTopPAreBothSet(string $model): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AttributeAgent)->prompt(
            'Hi',
            provider: 'anthropic',
            model: $model,
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return $body['temperature'] === 0.7
                && ! array_key_exists('top_p', $body);
        });
    }

    /**
     * Provide models that accept sampling parameters.
     */
    public static function samplingModels(): array
    {
        return [['claude-sonnet-4-6'], ['claude-haiku-4-5-20251001']];
    }

    public function testTopPIsSentWhenTemperatureIsNotSet(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        $agent = new #[TopP(0.8)] class implements Agent {
            use Promptable;

            /**
             * Get the agent's instructions.
             */
            public function instructions(): string
            {
                return 'You are a helpful assistant.';
            }
        };

        $agent->prompt('Hi', provider: 'anthropic', model: 'claude-sonnet-4-6');

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return $body['top_p'] === 0.8
                && ! array_key_exists('temperature', $body);
        });
    }

    #[DataProvider('nonSamplingModels')]
    public function testTemperatureAndTopPAreDroppedForModelsThatRejectSamplingParameters(string $model): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AttributeAgent)->prompt(
            'Hi',
            provider: 'anthropic',
            model: $model,
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return ! array_key_exists('temperature', $body)
                && ! array_key_exists('top_p', $body);
        });
    }

    /**
     * Provide models that reject sampling parameters.
     */
    public static function nonSamplingModels(): array
    {
        return [['claude-haiku-5-5'], ['claude-sonnet-5-5'], ['claude-opus-4-7'], ['claude-fable-5-1']];
    }

    public function testTemperatureAndTopPAreExcludedWhenNotSet(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent)->prompt(
            'Hi',
            provider: 'anthropic',
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return ! array_key_exists('temperature', $body)
                && ! array_key_exists('top_p', $body);
        });
    }

    public function testToolsWithStructuredOutputUseToolChoiceAnyWhenNativeStructuredOutputIsDisabled(): void
    {
        config(['ai.providers.anthropic' => [
            ...config('ai.providers.anthropic'),
            'use_native_structured_output' => false,
        ]]);

        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        (new ToolUsingAgent(fixed: true))->prompt(
            'Generate a number',
            provider: 'anthropic',
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return isset($body['tools'])
                && count($body['tools']) > 0
                && $body['tool_choice']['type'] === 'any';
        });
    }

    public function testRequestWithoutToolsExcludesToolFields(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent)->prompt(
            'Hi',
            provider: 'anthropic',
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return ! isset($body['tools'])
                && ! isset($body['tool_choice']);
        });
    }

    public function testRequestSendsCorrectAuthenticationHeaders(): void
    {
        config(['ai.providers.anthropic' => [
            ...config('ai.providers.anthropic'),
            'key' => 'test-key',
        ]]);

        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent)->prompt(
            'Hi',
            provider: 'anthropic',
        );

        Http::assertSent(fn ($request): bool => $request->hasHeader('x-api-key', 'test-key')
            && $request->hasHeader('anthropic-version', '2023-06-01'));
    }

    public function testRequestOmitsTheApiKeyHeaderWhenNoKeyIsConfigured(): void
    {
        config(['ai.providers.anthropic' => [
            ...config('ai.providers.anthropic'),
            'key' => null,
        ]]);

        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new AssistantAgent)->prompt(
            'Hi',
            provider: 'anthropic',
        );

        Http::assertSent(fn ($request): bool => ! $request->hasHeader('x-api-key')
            && $request->hasHeader('anthropic-version', '2023-06-01'));
    }

    public function testStructuredOutputUsesNativeOutputConfigByDefault(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['name' => 'Taylor', 'age' => 30]),
        ]);

        (new StructuredAgent)->prompt(
            'Tell me about Taylor',
            provider: 'anthropic',
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            $hasStructuredTool = false;

            foreach ($body['tools'] ?? [] as $tool) {
                if ($tool['name'] === 'output_structured_data') {
                    $hasStructuredTool = true;
                }
            }

            return $body['output_config']['format']['type'] === 'json_schema'
                && ! $hasStructuredTool;
        });
    }

    public function testNativeStructuredOutputKeepsItsFormatWhenProviderOptionsSetOutputConfig(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['name' => 'Taylor', 'age' => 30]),
        ]);

        (new StructuredWithThinkingAgent)->prompt(
            'Tell me about Taylor',
            provider: 'anthropic',
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return $body['output_config']['format']['type'] === 'json_schema'
                && $body['output_config']['effort'] === 'low'
                && $body['thinking']['type'] === 'enabled';
        });
    }

    #[DataProvider('nativeToolChoices')]
    public function testNativeStructuredOutputHonorsToolChoice(?ToolChoice $choice, array $expected, ?string $thinking = null): void
    {
        Http::fake(['api.anthropic.com/*' => $this->fakeStructuredResponse(['name' => 'Taylor', 'age' => 30])]);

        (new StructuredAgent)->withTools([new NamedTool('lookup')])->withMiddleware([
            fn (PendingStep $step, Closure $next): StepResult => $next($step->withToolChoice($choice)
                ->withProviderOptions($thinking === null ? [] : ['thinking' => ['type' => $thinking]])),
        ])->prompt('Tell me about Taylor', provider: 'anthropic');

        Http::assertSent(fn ($request): bool => $request['tool_choice'] === $expected
            && $request['output_config']['format']['type'] === 'json_schema'
            && ($request['thinking']['type'] ?? null) === $thinking);
    }

    /**
     * Provide explicit choices and the default for native structured output.
     */
    public static function nativeToolChoices(): array
    {
        return [
            [null, ['type' => 'auto']],
            [new ToolChoice(ToolChoice::none), ['type' => 'none']],
            [new ToolChoice(ToolChoice::required), ['type' => 'any']],
            [ToolChoice::tool('lookup'), ['type' => 'tool', 'name' => 'lookup']],
            [new ToolChoice(ToolChoice::required), ['type' => 'any'], 'disabled'],
            [ToolChoice::tool('lookup'), ['type' => 'tool', 'name' => 'lookup'], 'adaptive'],
        ];
    }

    public function testNativeStructuredOutputStripsUnsupportedConstraintsAndFoldsThemIntoDescriptions(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['score' => 5, 'tags' => ['a']]),
        ]);

        (new ConstrainedStructuredAgent)->prompt(
            'Score this',
            provider: 'anthropic',
        );

        Http::assertSent(function ($request): bool {
            $properties = $request->data()['output_config']['format']['schema']['properties'];

            $this->assertArrayNotHasKey('minimum', $properties['score']);
            $this->assertArrayNotHasKey('maximum', $properties['score']);
            $this->assertSame('Must be at least 1. Must be at most 10.', $properties['score']['description']);
            $this->assertArrayNotHasKey('minLength', $properties['summary']);
            $this->assertArrayNotHasKey('maxLength', $properties['summary']);
            $this->assertSame('Must be at least 1 character. Must be at most 280 characters.', $properties['summary']['description']);
            $this->assertArrayNotHasKey('maxItems', $properties['tags']);
            $this->assertSame(1, $properties['tags']['minItems']);
            $this->assertSame('Must contain at most 5 items.', $properties['tags']['description']);
            $this->assertArrayNotHasKey('maxLength', $properties['tags']['items']);
            $this->assertSame('Must be at most 20 characters.', $properties['tags']['items']['description']);

            return true;
        });
    }

    #[DataProvider('syntheticThinkingModes')]
    public function testStructuredOutputFallsBackToTheSyntheticToolWhenNativeStructuredOutputIsDisabled(?string $thinking): void
    {
        config(['ai.providers.anthropic' => [
            ...config('ai.providers.anthropic'),
            'use_native_structured_output' => false,
        ]]);

        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new StructuredAgent)->withMiddleware([
            fn (PendingStep $step, Closure $next): StepResult => $next($step->withProviderOptions(
                $thinking === null ? [] : ['thinking' => ['type' => $thinking]],
            )),
        ])->prompt(
            'Tell me about Taylor',
            provider: 'anthropic',
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            $hasStructuredTool = false;

            foreach ($body['tools'] ?? [] as $tool) {
                if ($tool['name'] === 'output_structured_data') {
                    $hasStructuredTool = true;
                }
            }

            return $hasStructuredTool
                && $body['tool_choice']['type'] === 'tool'
                && $body['tool_choice']['name'] === 'output_structured_data';
        });
    }

    /**
     * Cover omitted and explicitly disabled thinking for synthetic output.
     */
    public static function syntheticThinkingModes(): array
    {
        return [[null], ['disabled']];
    }

    public function testStructuredOutputWithThinkingUsesAutoToolChoiceWhenNativeStructuredOutputIsDisabled(): void
    {
        config(['ai.providers.anthropic' => [
            ...config('ai.providers.anthropic'),
            'use_native_structured_output' => false,
        ]]);

        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse(),
        ]);

        (new StructuredWithThinkingAgent)->prompt(
            'Tell me about Taylor',
            provider: 'anthropic',
        );

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            $hasStructuredTool = false;

            foreach ($body['tools'] ?? [] as $tool) {
                if ($tool['name'] === 'output_structured_data') {
                    $hasStructuredTool = true;
                }
            }

            return $hasStructuredTool
                && $body['tool_choice']['type'] === 'auto'
                && $body['thinking']['type'] === 'enabled';
        });
    }

    public function testNativeStructuredResponseIsCorrectlyParsed(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['name' => 'Taylor', 'age' => 30]),
        ]);

        $response = (new StructuredAgent)->prompt(
            'Tell me about Taylor',
            provider: 'anthropic',
        );
        $this->assertSame(['name' => 'Taylor', 'age' => 30], array_intersect_key($response->structured, ['name' => true, 'age' => true]));
    }

    public function testSyntheticToolStructuredResponseIsCorrectlyParsedWhenNativeStructuredOutputIsDisabled(): void
    {
        config(['ai.providers.anthropic' => [
            ...config('ai.providers.anthropic'),
            'use_native_structured_output' => false,
        ]]);

        Http::fake([
            'api.anthropic.com/*' => $this->fakeSyntheticStructuredResponse(['name' => 'Taylor', 'age' => 30]),
        ]);

        $response = (new StructuredAgent)->prompt(
            'Tell me about Taylor',
            provider: 'anthropic',
        );
        $this->assertSame(['name' => 'Taylor', 'age' => 30], array_intersect_key($response->structured, ['name' => true, 'age' => true]));
    }

    public function testResponseTextIsCorrectlyParsed(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse('Hypervel is a PHP framework'),
        ]);

        $response = (new AssistantAgent)->prompt(
            'What is Hypervel?',
            provider: 'anthropic',
        );

        $this->assertSame('Hypervel is a PHP framework', $response->text);
    }

    public function testResponseUsageIsCorrectlyParsed(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'id' => 'msg_123',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [['type' => 'text', 'text' => 'Hello']],
                'stop_reason' => 'end_turn',
                'usage' => [
                    'input_tokens' => 25,
                    'output_tokens' => 15,
                    'cache_creation_input_tokens' => 5,
                    'cache_read_input_tokens' => 3,
                    'output_tokens_details' => ['thinking_tokens' => 9],
                ],
            ]),
        ]);

        $response = (new AssistantAgent)->prompt(
            'Hi',
            provider: 'anthropic',
        );

        $this->assertSame(33, $response->usage->inputTokens);
        $this->assertSame(25, $response->usage->uncachedInputTokens());
        $this->assertSame(15, $response->usage->outputTokens);
        $this->assertSame(5, $response->usage->cacheWriteInputTokens);
        $this->assertSame(3, $response->usage->cacheReadInputTokens);
        $this->assertSame(9, $response->usage->reasoningTokens);
    }

    public function testReportsNoReasoningTokensWhenTheResponseOmitsTheBreakdown(): void
    {
        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'id' => 'msg_123',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-4-6',
                'content' => [['type' => 'text', 'text' => 'Hello']],
                'stop_reason' => 'end_turn',
                'usage' => [
                    'input_tokens' => 25,
                    'output_tokens' => 15,
                ],
            ]),
        ]);

        $response = (new AssistantAgent)->prompt(
            'Hi',
            provider: 'anthropic',
        );

        $this->assertSame(15, $response->usage->outputTokens);
        $this->assertNull($response->usage->reasoningTokens);
    }

    public function testRequiredToolChoiceMapsToAny(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        (new ToolChoiceAgent('required'))->prompt('Generate a number', provider: 'anthropic');

        Http::assertSent(fn ($request): bool => $request->data()['tool_choice'] === ['type' => 'any']);
    }

    public function testRequiredToolChoiceCanBeSetViaAttribute(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        (new AttributeToolChoiceAgent)->prompt('Generate a number', provider: 'anthropic');

        Http::assertSent(fn ($request): bool => $request->data()['tool_choice'] === ['type' => 'any']);
    }

    public function testNamedToolChoiceMapsToASpecificTool(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        (new ToolChoiceAgent(['tool' => 'custom_named_tool']))->prompt('Generate a number', provider: 'anthropic');

        Http::assertSent(fn ($request): bool => $request->data()['tool_choice'] === ['type' => 'tool', 'name' => 'custom_named_tool']);
    }

    public function testNoneToolChoicePreventsToolCalls(): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse('Sure'),
        ]);

        (new ToolChoiceAgent('none'))->prompt('Just talk', provider: 'anthropic');

        Http::assertSent(fn ($request): bool => $request->data()['tool_choice'] === ['type' => 'none']);
    }

    #[DataProvider('structuredToolChoices')]
    public function testNativeStructuredOutputHonorsTheToolChoice(string|array|null $toolChoice, array $expected): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeStructuredResponse(['number' => 42]),
        ]);

        (new class($toolChoice) extends ToolChoiceAgent implements HasStructuredOutput {
            /**
             * Get the output schema.
             */
            public function schema(JsonSchema $schema): array
            {
                return ['number' => $schema->integer()->required()];
            }
        })->prompt('Generate a number', provider: 'anthropic');

        Http::assertSent(fn ($request): bool => isset($request->data()['output_config'])
            && $request->data()['tool_choice'] === $expected);
    }

    /**
     * Provide agent tool choices for native structured output requests.
     *
     * @return array<string, array{0: null|array<string, string>|string, 1: array<string, string>}>
     */
    public static function structuredToolChoices(): array
    {
        return [
            'default' => [null, ['type' => 'auto']],
            'required' => ['required', ['type' => 'any']],
            'named tool' => [['tool' => 'custom_named_tool'], ['type' => 'tool', 'name' => 'custom_named_tool']],
            'none' => ['none', ['type' => 'none']],
        ];
    }

    #[DataProvider('structuredModes')]
    public function testForcingAToolWhileThinkingIsEnabledThrows(bool $structured): void
    {
        Http::fake([
            'api.anthropic.com/*' => $this->fakeTextResponse('The number is 42'),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Anthropic cannot force tool use while extended thinking is enabled.');

        $agent = $structured
            ? (new StructuredWithThinkingAgent)->withTools([new NamedTool('lookup')])->withMiddleware([
                fn (PendingStep $step, Closure $next): StepResult => $next($step->withToolChoice(ToolChoice::required)),
            ])
            : new ThinkingToolChoiceAgent;

        $agent->prompt('Generate a number', provider: 'anthropic');
    }

    /**
     * Provide plain and native structured output requests.
     */
    public static function structuredModes(): array
    {
        return [[false], [true]];
    }
}
