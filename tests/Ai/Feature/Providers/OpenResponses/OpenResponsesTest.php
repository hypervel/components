<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\OpenResponses;

use Closure;
use Hypervel\Ai\Ai;
use Hypervel\Ai\AiManager;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Exceptions\AiException;
use Hypervel\Ai\Exceptions\InvalidApiKeyException;
use Hypervel\Ai\Exceptions\ProviderOverloadedException;
use Hypervel\Ai\Exceptions\ProviderResponseException;
use Hypervel\Ai\Exceptions\RateLimitedException;
use Hypervel\Ai\Exceptions\StreamErrorException;
use Hypervel\Ai\Files\Base64Document;
use Hypervel\Ai\Files\Base64Image;
use Hypervel\Ai\Files\ProviderDocument;
use Hypervel\Ai\Files\ProviderImage;
use Hypervel\Ai\Files\RemoteDocument;
use Hypervel\Ai\Files\RemoteImage;
use Hypervel\Ai\Messages\AssistantMessage;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\PendingStep;
use Hypervel\Ai\Providers\OpenResponsesProvider;
use Hypervel\Ai\Providers\Tools\ToolSearch;
use Hypervel\Ai\Providers\Tools\WebSearch;
use Hypervel\Ai\Streaming\Events\Error;
use Hypervel\Ai\Streaming\Events\ReasoningDelta;
use Hypervel\Ai\Streaming\Events\ReasoningEnd;
use Hypervel\Ai\Streaming\Events\ReasoningStart;
use Hypervel\Ai\Streaming\Events\StreamEnd;
use Hypervel\Ai\Streaming\Events\ToolCall as ToolCallEvent;
use Hypervel\Ai\Streaming\Events\ToolInputDelta;
use Hypervel\Ai\Streaming\Events\ToolInputStart;
use Hypervel\Ai\Streaming\Events\ToolResult as ToolResultEvent;
use Hypervel\Ai\ToolChoice;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Client\Request;
use Hypervel\Http\Client\RequestException;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\Fixtures\Agents\AssistantAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\LabProviderOptionsAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\NestedStructuredAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\StructuredAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\ToolUsingAgent;
use Hypervel\Tests\Ai\Fixtures\Tools\FixedNumberGenerator;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_column;
use function array_map;
use function base64_encode;
use function Hypervel\Ai\agent;
use function implode;
use function iterator_to_array;
use function json_decode;
use function json_encode;

/**
 * Build a completed response envelope.
 */
function openResponsesBody(array $output, array $overrides = []): array
{
    return [
        'id' => 'resp_1',
        'object' => 'response',
        'status' => 'completed',
        'model' => 'local-model',
        'output' => $output,
        'usage' => ['input_tokens' => 3, 'output_tokens' => 2],
        ...$overrides,
    ];
}

/**
 * Build a response with a single text message.
 */
function openResponsesText(string $text): array
{
    return openResponsesBody([[
        'type' => 'message',
        'id' => 'msg_1',
        'status' => 'completed',
        'role' => 'assistant',
        'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]],
    ]]);
}

/**
 * Encode events as a server-sent event stream.
 */
function openResponsesStream(array $events): string
{
    return implode('', array_map(fn (array $event): string => 'data: ' . json_encode($event) . "\n\n", $events));
}

class OpenResponsesTest extends TestCase
{
    /**
     * Configure a local Open Responses endpoint.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('ai.providers.open-responses', [
            'driver' => 'open-responses',
            'url' => 'http://localhost:8080/v1/',
            'key' => 'test-key',
            'models' => ['text' => ['default' => 'local-model']],
        ]);
    }

    public function testTheProviderResolvesFromTheOpenResponsesDriver(): void
    {
        $this->assertSame('open-responses', Lab::OpenResponses->value);
        $this->assertInstanceOf(OpenResponsesProvider::class, app(AiManager::class)->textProvider('open-responses'));
    }

    public function testTheShippedConfigRegistersTheProvider(): void
    {
        $config = require __DIR__ . '/../../../../../src/ai/config/ai.php';

        $this->assertSame('open-responses', $config['providers']['open-responses']['driver']);
        $this->assertArrayHasKey('url', $config['providers']['open-responses']);
        $this->assertArrayHasKey('key', $config['providers']['open-responses']);
    }

    public function testTextRequestsPostToTheConfiguredResponsesEndpointWithBearerAuth(): void
    {
        Http::fake(['*' => Http::response(openResponsesText('Hello there'))]);

        $response = agent()->prompt('Hello', provider: 'open-responses');

        $this->assertSame('Hello there', $response->text);
        $this->assertSame('open-responses', $response->meta->provider);
        $this->assertSame('local-model', $response->meta->model);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://localhost:8080/v1/responses'
            && $request->hasHeader('Authorization', 'Bearer test-key')
            && $request['model'] === 'local-model'
            && $request['store'] === false
            && ! isset($request['include']));
    }

    #[DataProvider('missingKeys')]
    public function testTheAuthorizationHeaderIsOmittedWithoutAKey(?string $key): void
    {
        config(['ai.providers.open-responses.key' => $key]);

        Http::fake(['*' => Http::response(openResponsesText('Hi'))]);

        agent()->prompt('Hello', provider: 'open-responses');

        Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization'));
    }

    /**
     * Provide missing API keys.
     */
    public static function missingKeys(): array
    {
        return ['null' => [null], 'blank' => ['']];
    }

    #[DataProvider('missingUrls')]
    public function testAUrlIsRequired(?string $url): void
    {
        config(['ai.providers.open-responses.url' => $url]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("requires a 'url'");
        agent()->prompt('Hello', provider: 'open-responses');
    }

    /**
     * Provide missing endpoint URLs.
     */
    public static function missingUrls(): array
    {
        return ['null' => [null], 'blank' => ['  ']];
    }

    public function testADefaultModelIsRequiredUnlessOneIsPassed(): void
    {
        config(['ai.providers.open-responses.models' => []]);

        try {
            agent()->prompt('Hello', provider: 'open-responses');
            $this->fail('Expected a missing default model to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('requires a default text model', $exception->getMessage());
        }

        Http::fake(['*' => Http::response(openResponsesText('Hi'))]);

        agent()->prompt('Hello', provider: 'open-responses', model: 'explicit-model');

        Http::assertSent(fn (Request $request): bool => $request['model'] === 'explicit-model');
    }

    public function testTheCheapestAndSmartestModelsFallBackToTheDefault(): void
    {
        $provider = app(AiManager::class)->textProvider('open-responses');

        $this->assertSame('local-model', $provider->cheapestTextModel());
        $this->assertSame('local-model', $provider->smartestTextModel());
    }

    public function testStorageIsOptInThroughTheStoreOption(): void
    {
        config(['ai.providers.open-responses.store' => true]);

        Http::fake(['*' => Http::response(openResponsesText('Hi'))]);

        agent()->prompt('Hello', provider: 'open-responses');

        Http::assertSent(fn (Request $request): bool => $request['store'] === true);
    }

    public function testProviderOptionsResolveByTheConfiguredProviderName(): void
    {
        config(['ai.providers.my-server' => config('ai.providers.open-responses')]);

        Http::fake(['*' => Http::response(openResponsesText('Hi'))]);

        (new LabProviderOptionsAgent([
            'my-server' => ['top_logprobs' => 2],
            'open-responses' => ['ignored' => true],
        ]))->prompt('Hello', provider: 'my-server');

        Http::assertSent(fn (Request $request): bool => $request['top_logprobs'] === 2 && ! isset($request['ignored']));
    }

    public function testEncryptedReasoningCanBeRequestedThroughTheIncludeProviderOption(): void
    {
        Http::fake(['*' => Http::response(openResponsesText('Hi'))]);

        (new LabProviderOptionsAgent([
            'open-responses' => ['include' => ['reasoning.encrypted_content']],
        ]))->prompt('Hello', provider: 'open-responses');

        Http::assertSent(fn (Request $request): bool => $request['include'] === ['reasoning.encrypted_content']);
    }

    public function testAFailedResponseThrowsAnOpenResponsesError(): void
    {
        Http::fake(['*' => Http::response(openResponsesBody([], [
            'status' => 'failed',
            'error' => ['type' => 'server_error', 'message' => 'Model crashed.'],
        ]))]);

        try {
            agent()->prompt('Hello', provider: 'open-responses');
            $this->fail('Expected the provider failure.');
        } catch (ProviderResponseException $exception) {
            $this->assertSame('Open Responses Error: [server_error] Model crashed.', $exception->getMessage());
            $this->assertSame(5, $exception->usage?->totalTokens());
        }
    }

    public function testTextAcrossMessagesAndTrailingExtensionItemsIsParsed(): void
    {
        Http::fake(['*' => Http::response(openResponsesBody([
            ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'One']]],
            ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => ' two']]],
            ['type' => 'acme:trace', 'id' => 'tr_1'],
        ]))]);

        $response = agent()->prompt('Hello', provider: 'open-responses');

        $this->assertSame('One two', $response->text);
        $this->assertSame('stop', $response->steps->last()->finishReason->value);
    }

    public function testAStreamErrorWithoutACodeReportsItsType(): void
    {
        Http::fake(['*' => Http::response(openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'Bad input.']],
        ]), 200, ['Content-Type' => 'text/event-stream'])]);

        $events = [];

        try {
            foreach (agent()->stream('Hello', provider: 'open-responses') as $event) {
                $events[] = $event;
            }
        } catch (StreamErrorException) {
        }

        $error = collect($events)->first(fn ($event): bool => $event instanceof Error);

        $this->assertNotNull($error);
        $this->assertSame('invalid_request_error', $error->type);
        $this->assertSame('Bad input.', $error->message);
    }

    public function testStreamedReasoningWithoutDeltasIsKeptFromTheCompletedResponse(): void
    {
        Http::fake(['*' => Http::response(openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            ['type' => 'response.output_text.delta', 'delta' => 'Answer'],
            ['type' => 'response.output_text.done', 'text' => 'Answer'],
            ['type' => 'response.completed', 'response' => openResponsesBody([
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'content' => [['type' => 'reasoning_text', 'text' => 'Buffered thought']]],
                ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Answer']]],
            ])],
        ]), 200, ['Content-Type' => 'text/event-stream'])]);

        $stream = agent()->stream('Hello', provider: 'open-responses');

        foreach ($stream as $event);

        $end = $stream->events->whereInstanceOf(StreamEnd::class)->last();

        $this->assertSame('Answer', $stream->text);
        $this->assertSame('Buffered thought', $stream->reasoning);
        $this->assertSame('Buffered thought', $end->steps->last()->reasoning);
    }

    public function testStreamedReasoningDeltasAreKeptOverTheCompletedResponseReasoning(): void
    {
        Http::fake(['*' => Http::response(openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            ['type' => 'response.reasoning.delta', 'delta' => 'Streamed'],
            ['type' => 'response.output_text.delta', 'delta' => 'Answer'],
            ['type' => 'response.output_text.done', 'text' => 'Answer'],
            ['type' => 'response.completed', 'response' => openResponsesBody([
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'content' => [['type' => 'reasoning_text', 'text' => 'Buffered']]],
                ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Answer']]],
            ])],
        ]), 200, ['Content-Type' => 'text/event-stream'])]);

        $stream = agent()->stream('Hello', provider: 'open-responses');

        foreach ($stream as $event);

        $this->assertSame('Streamed', $stream->reasoning);
        $this->assertSame('Streamed', $stream->events->whereInstanceOf(StreamEnd::class)->last()->steps->last()->reasoning);
    }

    public function testMultiStepToolLoopsAreStatelessByDefaultAndReplayReasoningItems(): void
    {
        Http::fake([
            '*' => Http::sequence([
                Http::response(openResponsesBody([
                    ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'enc_blob_1'],
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
                ])),
                Http::response(openResponsesText('The number is 72019')),
            ]),
        ]);

        $response = (new ToolUsingAgent(fixed: true))->prompt('Generate a number', provider: 'open-responses');

        $this->assertSame('The number is 72019', $response->text);

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        $followUp = json_decode((string) $recorded[1][0]->body(), true);

        $this->assertArrayNotHasKey('previous_response_id', $followUp);
        $this->assertFalse($followUp['store'] ?? null);

        $input = collect($followUp['input']);

        $this->assertTrue($input->contains(fn ($item): bool => ($item['type'] ?? null) === 'reasoning'
                && ($item['encrypted_content'] ?? null) === 'enc_blob_1'));
        $this->assertTrue($input->contains(fn ($item): bool => ($item['type'] ?? null) === 'function_call_output'
                    && ($item['call_id'] ?? null) === 'call_1'));
    }

    public function testIncompleteFunctionCallsAreSkippedAlongsideCompletedCalls(): void
    {
        Http::fake([
            '*' => Http::sequence([
                Http::response(openResponsesBody([
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
                    ['type' => 'function_call', 'id' => 'fc_2', 'call_id' => 'call_2', 'name' => 'FixedNumberGenerator', 'arguments' => '{"broken', 'status' => 'incomplete'],
                ])),
                Http::response(openResponsesText('The number is 72019')),
            ]),
        ]);

        $response = (new ToolUsingAgent(fixed: true))->prompt('Generate a number', provider: 'open-responses');

        $this->assertSame('The number is 72019', $response->text);
        $this->assertCount(1, $response->steps[0]->toolCalls);
        $this->assertSame('call_1', $response->steps[0]->toolCalls[0]->resultId);

        $followUp = json_decode((string) Http::recorded()[1][0]->body(), true);
        $input = collect($followUp['input']);
        $inputCalls = $input->where('type', 'function_call')->values();
        $toolOutputs = $input->where('type', 'function_call_output')->values();

        $this->assertSame([], $response->steps[0]->replayBlocks);
        $this->assertCount(1, $inputCalls);
        $this->assertSame('call_1', $inputCalls[0]['call_id']);
        $this->assertCount(1, $toolOutputs);
        $this->assertSame('call_1', $toolOutputs[0]['call_id']);
    }

    public function testOptInStoreTrueUsesPreviousResponseIdInMultiStepToolLoops(): void
    {
        config(['ai.providers.open-responses.store' => true]);

        Http::fake([
            '*' => Http::sequence([
                Http::response(openResponsesBody([
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
                ])),
                Http::response(openResponsesText('Done')),
            ]),
        ]);

        (new ToolUsingAgent(fixed: true))->prompt('Generate a number', provider: 'open-responses');

        $first = json_decode((string) Http::recorded()[0][0]->body(), true);
        $followUp = json_decode((string) Http::recorded()[1][0]->body(), true);

        $this->assertTrue($first['store'] ?? null);
        $this->assertSame('resp_1', $followUp['previous_response_id'] ?? null);
        $this->assertTrue($followUp['store'] ?? null);
    }

    public function testStructuredOutputWithStrictAttributeSendsStrictTrue(): void
    {
        Http::fake(['*' => Http::response(openResponsesText('{"symbol":"Au"}'))]);

        (new StructuredAgent)->prompt('Gold?', provider: 'open-responses');

        Http::assertSent(function (Request $request): bool {
            $format = data_get(json_decode($request->body(), true), 'text.format');

            return ($format['type'] ?? null) === 'json_schema'
                && ($format['strict'] ?? null) === true;
        });
    }

    public function testStructuredOutputWithoutStrictAttributeSendsStrictFalse(): void
    {
        Http::fake(['*' => Http::response(openResponsesText('{"elements":[]}'))]);

        (new NestedStructuredAgent)->prompt('Elements?', provider: 'open-responses');

        Http::assertSent(function (Request $request): bool {
            $format = data_get(json_decode($request->body(), true), 'text.format');

            return ($format['type'] ?? null) === 'json_schema'
                && ($format['strict'] ?? null) === false;
        });
    }

    public function testUnsupportedProviderToolsAreStrippedAndToolSearchIsUnwrappedToPlainFunctions(): void
    {
        Http::fake(['*' => Http::response(openResponsesText('Done'))]);

        agent(tools: [
            new WebSearch,
            new ToolSearch([new FixedNumberGenerator]),
        ])->prompt('Hello', provider: 'open-responses');

        $body = json_decode((string) Http::recorded()[0][0]->body(), true);

        $this->assertCount(1, $body['tools']);
        $this->assertSame('function', $body['tools'][0]['type']);
        $this->assertSame('FixedNumberGenerator', $body['tools'][0]['name']);
    }

    public function testInputMessagesIncludeRequiredMessageItemType(): void
    {
        Http::fake(['*' => Http::response(openResponsesText('Hi'))]);

        agent(
            instructions: 'Be brief.',
            messages: [
                new UserMessage('First'),
                new AssistantMessage('Second'),
            ],
        )->prompt('Third', provider: Lab::OpenResponses);

        $body = json_decode((string) Http::recorded()[0][0]->body(), true);

        $this->assertSame(['message', 'message', 'message', 'message'], array_column($body['input'], 'type'));
        $this->assertSame(['system', 'user', 'assistant', 'user'], array_column($body['input'], 'role'));
    }

    #[DataProvider('reasoningEvents')]
    public function testStreamedOpenResponsesReasoningDeltasEmitReasoningEventsAndPopulateStreamReasoning(string $deltaType): void
    {
        Http::fake(['*' => Http::response(openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            ['type' => $deltaType, 'delta' => 'Step 1. '],
            ['type' => $deltaType, 'delta' => 'Step 2.'],
            ['type' => 'response.output_item.done', 'item' => ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []]],
            ['type' => 'response.output_text.delta', 'delta' => 'Done'],
            ['type' => 'response.output_text.done', 'text' => 'Done'],
            ['type' => 'response.completed', 'response' => openResponsesBody([
                ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'content' => [['type' => 'reasoning_text', 'text' => 'Step 1. Step 2.']]],
                ['type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'Done']]],
            ])],
        ]), 200, ['Content-Type' => 'text/event-stream'])]);

        $stream = agent()->stream('Think', provider: Lab::OpenResponses);
        $events = [];

        foreach ($stream as $event) {
            $events[] = $event;
        }

        $collection = collect($events);

        $this->assertCount(1, $collection->whereInstanceOf(ReasoningStart::class));
        $this->assertSame(['Step 1. ', 'Step 2.'], $collection->whereInstanceOf(ReasoningDelta::class)->pluck('delta')->all());
        $this->assertCount(1, $collection->whereInstanceOf(ReasoningEnd::class));
        $this->assertSame('Step 1. Step 2.', $stream->reasoning);
        $this->assertSame('Done', $stream->text);
    }

    /**
     * Provide supported reasoning delta events.
     */
    public static function reasoningEvents(): array
    {
        return [
            'raw reasoning delta' => ['response.reasoning.delta'],
            'summary reasoning delta' => ['response.reasoning_summary_text.delta'],
        ];
    }

    #[DataProvider('failedStreams')]
    public function testFailedStreamWithoutAnErrorObjectUsesUnknownError(array $errorEvent, string $expectedMessage, ?int $tokens): void
    {
        Http::fake(['*' => Http::response(openResponsesStream([
            ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
            $errorEvent,
        ]), 200, ['Content-Type' => 'text/event-stream'])]);

        $events = [];

        try {
            foreach (agent()->stream('Hello', provider: Lab::OpenResponses) as $event) {
                $events[] = $event;
            }
        } catch (StreamErrorException) {
        }

        $error = collect($events)->first(fn ($event): bool => $event instanceof Error);

        $this->assertNotNull($error);
        $this->assertSame('unknown_error', $error->type);
        $this->assertSame($expectedMessage, $error->message);
        $this->assertSame($tokens, $error->usage?->totalTokens());
    }

    /**
     * Provide failed streams with and without reported usage.
     */
    public static function failedStreams(): array
    {
        return [
            'response.failed with null error' => [['type' => 'response.failed', 'response' => ['error' => null]], 'Unknown error', null],
            'error with empty fields' => [['type' => 'error', 'code' => '', 'message' => ''], 'Unknown error', null],
            'response.failed with usage' => [['type' => 'response.failed', 'response' => ['usage' => ['input_tokens' => 4, 'output_tokens' => 1]]], 'Unknown error', 5],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function testMalformed200ResponsesAndFailedStatusWithoutErrorObjectThrowAiException(array|string $body, string $expectedMessage): void
    {
        Http::fake(['*' => Http::response($body, 200)]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage($expectedMessage);
        agent()->prompt('Hello', provider: Lab::OpenResponses);
    }

    /**
     * Provide invalid responses returned with HTTP 200.
     */
    public static function invalidResponses(): array
    {
        return [
            'non-json body' => ['<html>Bad Gateway</html>', 'Open Responses Error: [unknown] Unknown Open Responses error.'],
            'scalar json body' => ['"ok"', 'Open Responses Error: [unknown] Unknown Open Responses error.'],
            'missing output' => [['detail' => 'Unexpected response'], 'Expected an output array.'],
            'failed status without error' => [openResponsesBody([], ['status' => 'failed', 'error' => null]), 'The response failed without an error message.'],
        ];
    }

    #[DataProvider('httpFailures')]
    public function testHttpStatusErrorsMapToFailoverExceptions(int $status, array $body, string $exceptionClass): void
    {
        Http::fake(['*' => Http::response($body, $status)]);

        $this->expectException($exceptionClass);
        agent()->prompt('Hello', provider: Lab::OpenResponses);
    }

    /**
     * Provide HTTP errors and their expected exception types.
     */
    public static function httpFailures(): array
    {
        return [
            '401 invalid api key' => [401, ['error' => ['message' => 'Unauthorized']], InvalidApiKeyException::class],
            '429 rate limited' => [429, ['error' => ['message' => 'Too many requests']], RateLimitedException::class],
            '503 overloaded' => [503, ['error' => ['message' => 'Service unavailable']], ProviderOverloadedException::class],
            '400 bad request' => [400, ['error' => ['message' => 'Bad request']], RequestException::class],
        ];
    }

    public function testAttachmentsMapImagesAndDocumentsAndResolveProviderOptionsByProviderName(): void
    {
        config(['ai.providers.my-server' => config('ai.providers.open-responses')]);

        Http::fake(['*' => Http::response(openResponsesText('Seen'))]);

        $seenProvider = null;

        $image = (new Base64Image(base64_encode('png-bytes'), 'image/png'))
            ->withProviderOptions(function (Lab|string $provider) use (&$seenProvider): array {
                $seenProvider = $provider;

                return ['detail' => 'high'];
            });

        agent()->prompt(
            'Inspect these.',
            attachments: [
                $image,
                new RemoteImage('https://example.com/photo.png'),
                (new Base64Document(base64_encode('%PDF-1.1'), 'application/pdf'))->as('doc.pdf'),
                (new RemoteDocument('https://example.com/report.pdf'))->as('report.pdf'),
            ],
            provider: 'my-server',
        );

        $content = json_decode((string) Http::recorded()[0][0]->body(), true)['input'][0]['content'];

        $this->assertSame('my-server', $seenProvider);
        $this->assertSame('input_image', $content[1]['type']);
        $this->assertSame('high', $content[1]['detail']);
        $this->assertSame('input_image', $content[2]['type']);
        $this->assertSame('https://example.com/photo.png', $content[2]['image_url']);
        $this->assertSame('input_file', $content[3]['type']);
        $this->assertSame('doc.pdf', $content[3]['filename']);
        $this->assertSame('input_file', $content[4]['type']);
        $this->assertSame('https://example.com/report.pdf', $content[4]['file_url']);
        $this->assertSame('report.pdf', $content[4]['filename']);
    }

    #[DataProvider('hostedFiles')]
    public function testProviderHostedFileIDAttachmentsAreRejected(object $attachment): void
    {
        Http::fake(['*' => Http::response(openResponsesText('Never'))]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('provider-hosted file IDs');
        agent()->prompt('Inspect', attachments: [$attachment], provider: Lab::OpenResponses);
    }

    /**
     * Provide unsupported file-ID attachments.
     */
    public static function hostedFiles(): array
    {
        return [
            'ProviderImage' => [new ProviderImage('file_img_1')],
            'ProviderDocument' => [new ProviderDocument('file_doc_1')],
        ];
    }

    public function testStreamingMultiStepToolCallsEmitToolInputCallAndResultEvents(): void
    {
        Http::fake([
            '*' => Http::sequence([
                Http::response(openResponsesStream([
                    ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
                    ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator']],
                    ['type' => 'response.function_call_arguments.delta', 'output_index' => 0, 'item_id' => 'fc_1', 'delta' => '{}'],
                    ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{}'],
                    ['type' => 'response.completed', 'response' => openResponsesBody([
                        ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
                    ])],
                ]), 200, ['Content-Type' => 'text/event-stream']),
                Http::response(openResponsesStream([
                    ['type' => 'response.created', 'response' => ['id' => 'resp_2', 'model' => 'local-model']],
                    ['type' => 'response.output_text.delta', 'delta' => 'Result is 72019'],
                    ['type' => 'response.output_text.done', 'text' => 'Result is 72019'],
                    ['type' => 'response.completed', 'response' => openResponsesText('Result is 72019')],
                ]), 200, ['Content-Type' => 'text/event-stream']),
            ]),
        ]);

        $stream = agent(tools: [new FixedNumberGenerator])->stream('Generate a number', provider: Lab::OpenResponses);
        $events = [];

        foreach ($stream as $event) {
            $events[] = $event;
        }

        $collection = collect($events);

        $this->assertCount(1, $collection->whereInstanceOf(ToolInputStart::class));
        $this->assertCount(1, $collection->whereInstanceOf(ToolInputDelta::class));
        $this->assertCount(1, $collection->whereInstanceOf(ToolCallEvent::class));
        $this->assertCount(1, $collection->whereInstanceOf(ToolResultEvent::class));
        $this->assertSame('Result is 72019', $stream->text);
    }

    public function testStreamedToolCallsRunWhenReasoningFollowsThemInTheCompletedResponse(): void
    {
        Http::fake([
            '*' => Http::sequence([
                Http::response(openResponsesStream([
                    ['type' => 'response.created', 'response' => ['id' => 'resp_1', 'model' => 'local-model']],
                    ['type' => 'response.output_item.added', 'output_index' => 0, 'item' => ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator']],
                    ['type' => 'response.function_call_arguments.done', 'output_index' => 0, 'item_id' => 'fc_1', 'arguments' => '{}'],
                    ['type' => 'response.completed', 'response' => openResponsesBody([
                        ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
                        ['type' => 'reasoning', 'id' => 'rs_1', 'status' => 'completed', 'summary' => []],
                    ])],
                ]), 200, ['Content-Type' => 'text/event-stream']),
                Http::response(openResponsesStream([
                    ['type' => 'response.created', 'response' => ['id' => 'resp_2', 'model' => 'local-model']],
                    ['type' => 'response.output_text.delta', 'delta' => 'Result is 72019'],
                    ['type' => 'response.completed', 'response' => openResponsesText('Result is 72019')],
                ]), 200, ['Content-Type' => 'text/event-stream']),
            ]),
        ]);

        $stream = agent(tools: [new FixedNumberGenerator])->stream('Generate a number', provider: Lab::OpenResponses);
        $events = collect(iterator_to_array($stream, false));

        $this->assertCount(1, $events->whereInstanceOf(ToolResultEvent::class));
        $this->assertSame('Result is 72019', $stream->text);

        Http::assertSentCount(2);
    }

    public function testCustomHeadersToolChoiceAndOnDemandAiBuildWorkForOpenResponses(): void
    {
        Http::fake([
            '*' => Http::sequence([
                Http::response(openResponsesBody([
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
                ])),
                Http::response(openResponsesText('72019')),
            ]),
        ]);

        $provider = Ai::build([
            'driver' => 'open-responses',
            'url' => 'http://localhost:9090/v1',
            'key' => 'secret-key',
            'headers' => ['X-Custom-Header' => 'abc123'],
            'models' => ['text' => ['default' => 'on-demand-model']],
        ]);

        $response = (new AssistantAgent)
            ->withTools([new FixedNumberGenerator])
            ->withMiddleware([fn (PendingStep $step, Closure $next) => $next($step->withToolChoice($step->isFirstStep() ? ToolChoice::tool('FixedNumberGenerator') : ToolChoice::none))])
            ->prompt('Fetch a number.', provider: $provider);

        $recorded = Http::recorded();
        $first = json_decode((string) $recorded[0][0]->body(), true);
        $second = json_decode((string) $recorded[1][0]->body(), true);

        $this->assertSame('72019', $response->text);
        $this->assertSame('http://localhost:9090/v1/responses', $recorded[0][0]->url());
        $this->assertTrue($recorded[0][0]->hasHeader('X-Custom-Header', 'abc123'));
        $this->assertSame('on-demand-model', $first['model']);
        $this->assertSame(['type' => 'function', 'name' => 'FixedNumberGenerator'], $first['tool_choice']);
        $this->assertSame('none', $second['tool_choice']);
    }
}
