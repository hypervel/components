<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\LaravelCloud;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response as Psr7Response;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Ai\AiManager;
use Hypervel\Ai\Approvals\Decisions;
use Hypervel\Ai\Classification;
use Hypervel\Ai\Classification\Boolean;
use Hypervel\Ai\Classification\Choice;
use Hypervel\Ai\Classification\Score;
use Hypervel\Ai\Embeddings;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Exceptions\InsufficientCreditsException;
use Hypervel\Ai\Exceptions\InvalidApiKeyException;
use Hypervel\Ai\Exceptions\ProviderOverloadedException;
use Hypervel\Ai\Exceptions\RateLimitedException;
use Hypervel\Ai\Files\Document;
use Hypervel\Ai\Files\Image;
use Hypervel\Ai\Messages\AssistantMessage;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\Providers\LaravelCloudProvider;
use Hypervel\Ai\Streaming\Events\StreamEnd;
use Hypervel\Ai\Streaming\Events\StreamStart;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Http\Client\Events\ResponseReceived;
use Hypervel\Http\Client\Request;
use Hypervel\Http\Client\RequestException;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Http;
use Hypervel\Support\Sleep;
use Hypervel\Tests\Ai\Fixtures\Agents\LabProviderOptionsAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\MultiStepToolAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\RememberingApprovableAgent;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_column;
use function array_map;
use function base64_encode;
use function Hypervel\Ai\agent;
use function implode;
use function in_array;
use function is_array;
use function iterator_to_array;
use function json_decode;
use function json_encode;
use function str_ends_with;

class LaravelCloudGatewayTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Configure the gateway provider with a test key.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('ai.providers.laravel-cloud', [
            'driver' => 'laravel-cloud',
            'key' => 'cloud-key',
            'url' => 'https://gateway.laravel.cloud',
        ]);
    }

    public function testTheLaravelCloudProviderIsConfiguredWithClaudeDefaults(): void
    {
        $config = require __DIR__ . '/../../../../../src/ai/config/ai.php';

        $this->assertSame('laravel-cloud', $config['providers']['laravel-cloud']['driver']);

        $provider = app(AiManager::class)->textProvider('laravel-cloud');

        $this->assertInstanceOf(LaravelCloudProvider::class, $provider);
        $this->assertSame('anthropic/claude-sonnet-5-5', $provider->defaultTextModel());
        $this->assertSame('anthropic/claude-haiku-5-5', $provider->cheapestTextModel());
        $this->assertSame('anthropic/claude-opus-5-5', $provider->smartestTextModel());
    }

    public function testTheDefaultModelsCanBeOverridden(): void
    {
        config(['ai.providers.laravel-cloud.models.text' => ['default' => 'openai/gpt-5-4', 'cheapest' => 'openai/gpt-oss-120b']]);

        $provider = app(AiManager::class)->textProvider('laravel-cloud');

        $this->assertSame('openai/gpt-5-4', $provider->defaultTextModel());
        $this->assertSame('openai/gpt-oss-120b', $provider->cheapestTextModel());
        $this->assertSame('anthropic/claude-opus-5-5', $provider->smartestTextModel());
    }

    #[TestWith(['anthropic/claude-opus-5-5'])]
    #[TestWith(['claude-opus-5-5'])]
    public function testClaudeModelsAreSentUnprefixedToTheAnthropicEndpointWithBearerAuth(string $model): void
    {
        Http::fake(['*' => Http::response($this->anthropicResponse())]);

        $response = agent()->prompt('Hello', provider: 'laravel-cloud', model: $model);

        $this->assertSame('Hello from Claude', $response->text);
        $this->assertSame('laravel-cloud', $response->meta->provider);
        $this->assertSame($model, $response->meta->model);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://gateway.laravel.cloud/v1/anthropic/v1/messages'
            && $request->hasHeader('Authorization', 'Bearer cloud-key')
            && $request->hasHeader('anthropic-version', '2023-06-01')
            && ! $request->hasHeader('anthropic-beta')
            && ! $request->hasHeader('x-api-key')
            && $this->body($request)['model'] === 'claude-opus-5-5');
    }

    public function testTheAnthropicVersionAndBetaHeadersCanBeConfigured(): void
    {
        config(['ai.providers.laravel-cloud.version' => '2024-01-01', 'ai.providers.laravel-cloud.anthropic_beta' => 'web-fetch-2025-09-10']);

        Http::fake(['*' => Http::response($this->anthropicResponse())]);

        agent()->prompt('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-haiku-4-5');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('anthropic-version', '2024-01-01')
            && $request->hasHeader('anthropic-beta', 'web-fetch-2025-09-10'));
    }

    #[TestWith(['openai/gpt-5-4'])]
    #[TestWith(['openai/gpt-oss-120b'])]
    #[TestWith(['deepseek/deepseek-v3-2'])]
    #[TestWith(['mistral/mistral-large-3'])]
    public function testEveryOtherModelIsSentStatelesslyToTheOpenResponsesEndpoint(string $model): void
    {
        Http::fake(['*' => Http::response($this->responsesResponse(model: $model))]);

        $response = agent()->prompt('Hello', provider: 'laravel-cloud', model: $model);

        $this->assertSame('Hello from GPT', $response->text);
        $this->assertSame($model, $response->meta->model);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://gateway.laravel.cloud/v1/openai/v1/responses'
            && $request->hasHeader('Authorization', 'Bearer cloud-key')
            && $this->body($request)['model'] === $model
            && $this->body($request)['store'] === false
            && ! isset($this->body($request)['include']));
    }

    public function testTheStoreOptionCannotMakeTheOpenResponsesRouteStateful(): void
    {
        config(['ai.providers.laravel-cloud.store' => true]);

        Http::fake(['*' => Http::sequence()
            ->push([...$this->responsesResponse(), 'id' => 'resp_tool', 'output' => [[
                'type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'FixedNumberGenerator', 'arguments' => '{}', 'status' => 'completed',
            ]]])
            ->push($this->responsesResponse('The number is 42'))]);

        $response = (new MultiStepToolAgent)->prompt('Number?', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

        $this->assertSame('The number is 42', $response->text);

        $requests = Http::recorded()->map(fn (array $pair): array => $this->body($pair[0]));

        $this->assertCount(2, $requests);
        $this->assertArrayNotHasKey('previous_response_id', $requests[1]);
        $this->assertFalse($requests[1]['store']);
        $this->assertSame(
            ['message', 'message', 'function_call', 'function_call_output'],
            collect($requests[1]['input'])->pluck('type')->filter()->values()->all(),
        );
    }

    #[TestWith(['https://gw.example.test'], 'root')]
    #[TestWith(['https://gw.example.test/'], 'trailing slash')]
    #[TestWith(['https://gw.example.test/v1/anthropic/v1'], 'anthropic v1')]
    #[TestWith(['https://gw.example.test/v1/anthropic/'], 'anthropic')]
    #[TestWith(['https://gw.example.test/v1/openai/v1/'], 'openai v1')]
    #[TestWith(['https://gw.example.test/v1/openai'], 'openai')]
    public function testTheConfiguredUrlIsNormalizedToTheGatewayRoot(string $url): void
    {
        config(['ai.providers.laravel-cloud.url' => $url]);

        Http::fake([
            '*/v1/anthropic/v1/messages' => Http::response($this->anthropicResponse()),
            '*/v1/openai/v1/responses' => Http::response($this->responsesResponse()),
        ]);

        agent()->prompt('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');
        agent()->prompt('Hello', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

        $this->assertSame([
            'https://gw.example.test/v1/anthropic/v1/messages',
            'https://gw.example.test/v1/openai/v1/responses',
        ], Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->all());
    }

    public function testEachRouteMergesItsOwnLabOptionsWithTheLaravelCloudOptions(): void
    {
        Http::fake([
            '*/v1/anthropic/v1/messages' => Http::response($this->anthropicResponse()),
            '*/v1/openai/v1/responses' => Http::response($this->responsesResponse()),
        ]);

        $agent = new LabProviderOptionsAgent([
            'anthropic' => ['top_k' => 5, 'metadata' => ['user_id' => 'anthropic']],
            'open-responses' => ['top_logprobs' => 2, 'metadata' => ['user_id' => 'open-responses']],
            'laravel-cloud' => ['metadata' => ['user_id' => 'laravel-cloud']],
        ]);

        $agent->prompt('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');
        $agent->prompt('Hello', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

        [$anthropic, $responses] = Http::recorded()->map(fn (array $pair): array => $this->body($pair[0]))->all();

        $this->assertSame(5, $anthropic['top_k']);
        $this->assertArrayNotHasKey('top_logprobs', $anthropic);
        $this->assertSame(['user_id' => 'laravel-cloud'], $anthropic['metadata']);
        $this->assertSame(2, $responses['top_logprobs']);
        $this->assertArrayNotHasKey('top_k', $responses);
        $this->assertSame(['user_id' => 'laravel-cloud'], $responses['metadata']);
    }

    #[DataProvider('providerFileAttachments')]
    public function testProviderFileIdsAreRejectedOnBothRoutes(string $model, object $attachment): void
    {
        Http::fake();

        try {
            agent()->prompt('Read this', [$attachment], provider: 'laravel-cloud', model: $model);
            $this->fail('The provider file attachment was not rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('does not support provider file IDs', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    /**
     * Provide provider file attachments for each gateway route.
     */
    public static function providerFileAttachments(): iterable
    {
        yield 'anthropic image' => ['anthropic/claude-sonnet-5', Image::fromId('file_1')];
        yield 'anthropic document' => ['anthropic/claude-sonnet-5', Document::fromId('file_1')];
        yield 'responses image' => ['openai/gpt-5-4', Image::fromId('file_1')];
        yield 'responses document' => ['openai/gpt-5-4', Document::fromId('file_1')];
    }

    #[DataProvider('remoteFileAttachments')]
    public function testRemoteFileUrlsAreRejectedOnBothRoutes(string $model, object $attachment): void
    {
        Http::fake();

        try {
            agent()->prompt('Read this', [$attachment], provider: 'laravel-cloud', model: $model);
            $this->fail('The remote file attachment was not rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('does not support remote file URLs', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    /**
     * Provide remote file attachments for each gateway route.
     */
    public static function remoteFileAttachments(): iterable
    {
        yield 'anthropic image' => ['anthropic/claude-sonnet-5', Image::fromUrl('https://files.example.com/logo.png')];
        yield 'anthropic document' => ['anthropic/claude-sonnet-5', Document::fromUrl('https://files.example.com/report.pdf')];
        yield 'responses image' => ['openai/gpt-5-4', Image::fromUrl('https://files.example.com/logo.png')];
        yield 'responses document' => ['openai/gpt-5-4', Document::fromUrl('https://files.example.com/report.pdf')];
    }

    public function testAClaudeTurnPausedForApprovalIsReplayedGenericallyWhenResumedOnTheOpenResponsesRoute(): void
    {
        config(['ai.conversations.generate_title' => false]);

        Http::fake([
            '*/v1/anthropic/v1/messages' => Http::response([
                'id' => 'msg_1',
                'type' => 'message',
                'role' => 'assistant',
                'model' => 'claude-sonnet-5',
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'Hmm', 'signature' => 'sig'],
                    ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'ApprovableNumberGenerator', 'input' => (object) []],
                ],
                'stop_reason' => 'tool_use',
                'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
            ]),
            '*/v1/openai/v1/responses' => Http::response($this->responsesResponse('The number is 72019.')),
        ]);

        $user = (object) ['id' => 1];

        $paused = (new RememberingApprovableAgent)->forUser($user)
            ->prompt('Generate a number', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');

        $this->assertTrue($paused->hasPendingApprovals());

        $resumed = (new RememberingApprovableAgent)->continue($paused->conversationId, $user)
            ->prompt(Decisions::from([$paused->pendingApprovals[0]->id => true]), provider: 'laravel-cloud', model: 'openai/gpt-5-4');

        $this->assertSame('The number is 72019.', $resumed->text);

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/v1/openai/v1/responses')) {
                return false;
            }

            $types = array_column($this->body($request)['input'], 'type');

            return in_array('function_call', $types, true)
                && in_array('function_call_output', $types, true)
                && ! in_array('thinking', $types, true)
                && ! in_array('tool_use', $types, true);
        });
    }

    public function testAnOpenResponsesTurnPausedForApprovalIsReplayedGenericallyWhenResumedOnTheAnthropicRoute(): void
    {
        config(['ai.conversations.generate_title' => false]);

        Http::fake([
            '*/v1/openai/v1/responses' => Http::response([
                'id' => 'resp_1',
                'status' => 'completed',
                'model' => 'openai/gpt-5-4',
                'output' => [
                    ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []],
                    ['type' => 'function_call', 'id' => 'fc_1', 'call_id' => 'call_1', 'name' => 'ApprovableNumberGenerator', 'arguments' => '{}', 'status' => 'completed'],
                ],
                'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
            ]),
            '*/v1/anthropic/v1/messages' => Http::response($this->anthropicResponse('The number is 72019.')),
        ]);

        $user = (object) ['id' => 1];

        $paused = (new RememberingApprovableAgent)->forUser($user)
            ->prompt('Generate a number', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

        $this->assertTrue($paused->hasPendingApprovals());

        $resumed = (new RememberingApprovableAgent)->continue($paused->conversationId, $user)
            ->prompt(Decisions::from([$paused->pendingApprovals[0]->id => true]), provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');

        $this->assertSame('The number is 72019.', $resumed->text);

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/v1/anthropic/v1/messages')) {
                return false;
            }

            $types = collect($this->body($request)['messages'])
                ->flatMap(fn (array $message): array => is_array($message['content']) ? array_column($message['content'], 'type') : [])
                ->all();

            return in_array('tool_use', $types, true)
                && in_array('tool_result', $types, true)
                && ! in_array('reasoning', $types, true)
                && ! in_array('function_call', $types, true);
        });
    }

    public function testMatchingHistoryIsReplayedVerbatimOnEachRoute(): void
    {
        Http::fake([
            '*/v1/anthropic/v1/messages' => Http::response($this->anthropicResponse()),
            '*/v1/openai/v1/responses' => Http::response($this->responsesResponse()),
        ]);

        $thinking = ['type' => 'thinking', 'thinking' => 'Hmm', 'signature' => 'sig'];
        $reasoning = ['type' => 'reasoning', 'id' => 'rs_1', 'summary' => [], 'encrypted_content' => 'enc'];

        agent(messages: [new UserMessage('Hi'), new AssistantMessage('A', replayBlocks: [$thinking, ['type' => 'text', 'text' => 'A']])])
            ->prompt('Again', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');
        agent(messages: [new UserMessage('Hi'), new AssistantMessage('B', replayBlocks: [$reasoning, ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'B']]]])])
            ->prompt('Again', provider: 'laravel-cloud', model: 'openai/gpt-5-4');

        [$anthropic, $responses] = Http::recorded()->map(fn (array $pair): array => $this->body($pair[0]))->all();

        $this->assertSame($thinking, $anthropic['messages'][1]['content'][0]);
        $this->assertSame($reasoning, $responses['input'][1]);
    }

    public function testStreamedClaudeResponsesReportTheRequestedCatalogModel(): void
    {
        Http::fake(['*' => Http::response($this->sse([
            ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'model' => 'us.anthropic.claude-opus-5-5-v1:0', 'role' => 'assistant', 'content' => [], 'usage' => ['input_tokens' => 3, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Streamed']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 1]],
            ['type' => 'message_stop'],
        ]), 200, ['Content-Type' => 'text/event-stream'])]);

        $stream = agent()->stream('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-opus-5-5');

        iterator_to_array($stream, false);

        $this->assertSame('Streamed', $stream->text);
        $this->assertSame('anthropic/claude-opus-5-5', $stream->events->whereInstanceOf(StreamStart::class)->first()->model);
        $this->assertSame('anthropic/claude-opus-5-5', $stream->events->whereInstanceOf(StreamEnd::class)->last()->steps->last()->meta->model);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/anthropic/v1/messages'));
    }

    /**
     * @param class-string<Throwable> $exception
     */
    #[TestWith([401, ['error' => ['code' => 'unauthorized']], [], InvalidApiKeyException::class, 1], 'unauthorized')]
    #[TestWith([403, ['error' => ['code' => 'organization_disabled']], [], InvalidApiKeyException::class, 1], 'organization disabled')]
    #[TestWith([403, ['error' => ['code' => 'network_not_allowed']], [], InvalidApiKeyException::class, 1], 'network not allowed')]
    #[TestWith([429, ['error' => ['code' => 'rate_limited']], [], InvalidApiKeyException::class, 1], 'failed auth lockout')]
    #[TestWith([429, ['error' => ['code' => 'rate_limited']], ['Retry-After' => '60'], RateLimitedException::class, 1], 'key rate limited')]
    #[TestWith([429, ['error' => ['code' => 'throttled']], ['Retry-After' => '1'], RateLimitedException::class, 2], 'upstream throttled')]
    #[TestWith([500, ['error' => ['code' => 'upstream_error']], ['Retry-After' => '1'], ProviderOverloadedException::class, 2], 'internal error')]
    #[TestWith([529, ['error' => ['code' => 'overloaded']], ['Retry-After' => '1'], ProviderOverloadedException::class, 2], 'overloaded')]
    public function testGatewayErrorsMapToTypedExceptions(int $status, array $body, array $headers, string $exception, int $requests): void
    {
        Sleep::fake();

        Http::fake(['*' => Http::response($body, $status, $headers)]);

        try {
            agent()->prompt('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5');
            $this->fail('The gateway error was not thrown.');
        } catch (Throwable $caught) {
            $this->assertInstanceOf($exception, $caught);
        }

        Http::assertSentCount($requests);
    }

    public function testTheOpenResponsesRouteUsesTheSameErrorHandling(): void
    {
        Sleep::fake();

        Http::fake(['*' => Http::response(['error' => ['code' => 'rate_limited']], 429)]);

        try {
            agent()->prompt('Hello', provider: 'laravel-cloud', model: 'openai/gpt-5-4');
            $this->fail('The gateway error was not thrown.');
        } catch (InvalidApiKeyException) {
        }

        Http::assertSentCount(1);
    }

    #[TestWith(['claude-nonexistent-9', 404, ['type' => 'error', 'error' => ['type' => 'not_found_error', 'code' => 'unknown_model', 'message' => 'Unknown model "claude-nonexistent-9".']]], 'anthropic route')]
    #[TestWith(['mistral/magistral-small-2509', 400, ['error' => ['message' => 'mistral/magistral-small-2509 does not support tools.', 'type' => 'invalid_request_error', 'code' => 'invalid_request']]], 'responses route')]
    public function testStreamedErrorResponsesKeepTheGatewayMessage(string $model, int $status, array $body): void
    {
        Http::fake(fn () => Create::promiseFor(new Psr7Response($status, ['Content-Type' => 'application/json'], new NoSeekStream(Utils::streamFor(json_encode($body))))));

        try {
            iterator_to_array(agent()->stream('Hello', provider: 'laravel-cloud', model: $model), false);

            $this->fail('The rejected request did not throw.');
        } catch (RequestException $exception) {
            $this->assertStringStartsWith("HTTP request returned status code {$status}:\n{", $exception->getMessage());
            $this->assertSame($body, $exception->response->json());
            $this->assertNotNull($exception->response->effectiveUri());
        }
    }

    /**
     * @param class-string<Throwable> $exception
     */
    #[TestWith([['error' => ['code' => 'rate_limited']], InvalidApiKeyException::class], 'failed auth lockout')]
    #[TestWith([['error' => ['code' => 'insufficient_quota']], InsufficientCreditsException::class], 'insufficient quota')]
    #[TestWith([['error' => ['code' => 'insufficient_quota', 'message' => 'Balance exhausted']], InsufficientCreditsException::class, ['Retry-After' => '0']], 'quota with retry header')]
    public function testStreamedRateLimitResponsesAreClassifiedByTheirBody(array $body, string $exception, array $headers = []): void
    {
        Http::fake(fn () => Create::promiseFor(new Psr7Response(429, ['Content-Type' => 'application/json', ...$headers], new NoSeekStream(Utils::streamFor(json_encode($body))))));

        try {
            iterator_to_array(agent()->stream('Hello', provider: 'laravel-cloud', model: 'anthropic/claude-sonnet-5'), false);
            $this->fail('The gateway error was not thrown.');
        } catch (Throwable $caught) {
            $this->assertInstanceOf($exception, $caught);
            if ($headers !== []) {
                $this->assertStringContainsString('Balance exhausted', $caught->getPrevious()->getMessage());
            }
        }

        Http::assertSentCount(1);
    }

    public function testStreamedQuotaResponseAlreadyDecodedByAListenerRetainsItsClassification(): void
    {
        Event::listen(ResponseReceived::class, static function (ResponseReceived $event): void {
            if ($event->response->failed()) {
                $event->response->json(flags: 0);
            }
        });
        Http::fake(fn () => Create::promiseFor(new Psr7Response(429, [], new NoSeekStream(Utils::streamFor('{"error":{"code":"insufficient_quota"}}')))));

        $this->expectException(InsufficientCreditsException::class);
        iterator_to_array(agent()->stream('Hello', provider: 'laravel-cloud'), false);
    }

    public function testOverloadStatusDoesNotRequireReadingTheErrorBody(): void
    {
        $stream = FnStream::decorate(new NoSeekStream(Utils::streamFor('')), [
            'getContents' => static fn () => throw new RuntimeException('Body read timed out.'),
        ]);
        Http::fake(fn () => Create::promiseFor(new Psr7Response(503, [], $stream)));

        $this->expectException(ProviderOverloadedException::class);
        iterator_to_array(agent()->stream('Hello', provider: 'laravel-cloud'), false);
    }

    public function testARequestExceptionDuringCancellationIsNotRetriedOrTranslated(): void
    {
        $canceled = new CanceledException;
        Event::listen(ResponseReceived::class, static function (ResponseReceived $event) use ($canceled): void {
            try {
                throw $canceled;
            } finally {
                $event->response->throw();
            }
        });
        Http::fake(fn () => Create::promiseFor(new Psr7Response(503, ['Retry-After' => '0'], new NoSeekStream(Utils::streamFor('busy')))));

        $this->assertThrows(
            fn () => iterator_to_array(agent()->stream('Hello', provider: 'laravel-cloud'), false),
            fn (RequestException $exception): bool => $exception->getPrevious() === $canceled,
        );
        Http::assertSentCount(1);
    }

    public function testEmbeddingsAreSentToTheGatewayEmbeddingsEndpointWithNovaAt1024DimensionsByDefaultAndReturnedInInputOrder(): void
    {
        Http::fake(['*' => Http::response([
            'object' => 'list',
            'model' => 'amazon/nova-2-multimodal-embeddings',
            'data' => [
                ['object' => 'embedding', 'index' => 1, 'embedding' => [0.3, 0.4]],
                ['object' => 'embedding', 'index' => 0, 'embedding' => [0.1, 0.2]],
            ],
            'usage' => ['prompt_tokens' => 4, 'total_tokens' => 4],
        ])]);

        $response = Embeddings::for(['Hello', 'World'])->generate(provider: 'laravel-cloud');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://gateway.laravel.cloud/v1/openai/v1/embeddings'
            && $request->hasHeader('Authorization', 'Bearer cloud-key')
            && $request->data() === ['model' => 'amazon/nova-2-multimodal-embeddings', 'input' => ['Hello', 'World'], 'dimensions' => 1024]);

        $this->assertSame([[0.1, 0.2], [0.3, 0.4]], $response->embeddings);
        $this->assertSame(4, $response->usage->inputTokens);
        $this->assertSame('laravel-cloud', $response->meta->provider);
    }

    public function testClassificationIsSentToTheClefEndpointAtTheGatewayRootInTheCloudflareWireFormat(): void
    {
        config(['ai.providers.laravel-cloud.url' => 'https://gateway.laravel.cloud/v1/openai/v1']);

        Http::fake(['*' => Http::response([
            'model' => 'cloudflare/clef-2',
            'answers' => [
                'urgent' => ['type' => 'noul', 'noul' => 0.9943],
                'team' => ['type' => 'choice', 'choice' => 'technical', 'probabilities' => ['billing' => 0.0346, 'technical' => 0.9654], 'confidence' => 0.8664],
                'severity' => ['type' => 'score', 'score' => 2.9464, 'legend' => ['0' => 'None', '1' => 'Minor', '2' => 'Major', '3' => 'Critical'], 'probabilities' => ['0' => 0.0011, '1' => 0.0014, '2' => 0.0475, '3' => 0.95], 'confidence' => 0.873],
            ],
            'usage' => ['input_tokens' => 303, 'output_tokens' => 0],
        ])]);

        $response = Classification::of('Checkout failing for everyone for an hour.')
            ->questions([
                'urgent' => new Boolean('Is this urgent?'),
                'team' => new Choice('Which team?', ['billing' => 'Payments', 'technical' => 'Outages']),
                'severity' => new Score('How severe?', ['None', 'Minor', 'Major', 'Critical']),
            ])->classify(provider: 'laravel-cloud');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://gateway.laravel.cloud/v1/cloudflare/v1/evaluate'
            && $request->hasHeader('Authorization', 'Bearer cloud-key')
            && $this->body($request) === [
                'model' => 'cloudflare/clef-2',
                'state' => 'Checkout failing for everyone for an hour.',
                'questions' => [
                    'urgent' => ['type' => 'noul', 'instructions' => 'Is this urgent?'],
                    'team' => ['type' => 'choice', 'instructions' => 'Which team?', 'criteria' => ['billing' => 'Payments', 'technical' => 'Outages']],
                    'severity' => ['type' => 'score', 'instructions' => 'How severe?', 'criteria' => ['None', 'Minor', 'Major', 'Critical']],
                ],
            ]);

        $this->assertSame(0.9943, $response['urgent']->probability);
        $this->assertSame('technical', $response['team']->choice);
        $this->assertSame(2.9464, $response['severity']->score);
        $this->assertSame(0.95, $response['severity']->probabilities[3]);
        $this->assertSame(303, $response->usage->inputTokens);
        $this->assertSame('cloudflare/clef-2', $response->meta->model);
    }

    #[DataProvider('classificationImageStates')]
    public function testClassificationImagesAreSentInlineWithTheirOptionsAndNamedImagesAreLabeledByPositionInTheState(string|array $state, array $expected): void
    {
        Http::fake(['*' => Http::response(['model' => 'cloudflare/clef-2', 'answers' => [], 'usage' => ['input_tokens' => 1, 'output_tokens' => 0]])]);

        $red = file_get_contents(__DIR__ . '/../../../Fixtures/Images/red.png');
        $blue = file_get_contents(__DIR__ . '/../../../Fixtures/Images/blue.jpg');

        Classification::of($state, [
            Image::fromPath(__DIR__ . '/../../../Fixtures/Images/red.png')->withProviderOptions(fn (Lab|string $provider): array => $provider === Lab::LaravelCloud ? ['detail' => 'high'] : []),
            'back' => Image::fromPath(__DIR__ . '/../../../Fixtures/Images/blue.jpg'),
        ])->question('color', new Boolean('Is the back blue?'))->classify(provider: 'laravel-cloud');

        Http::assertSent(fn (Request $request): bool => $this->body($request)['state'] === $expected
            && $this->body($request)['images'] === [
                ['detail' => 'high', 'content_type' => 'image/png', 'base64' => base64_encode($red)],
                ['content_type' => 'image/jpeg', 'base64' => base64_encode($blue)],
            ]);
    }

    /**
     * Provide classification states paired with their expected labeled states.
     */
    public static function classificationImageStates(): array
    {
        return [
            'text state' => ['Product photos.', ['Product photos.', 'Image 2: back']],
            'list state' => [['Product photos.', 'Uploaded today.'], ['Product photos.', 'Uploaded today.', 'Image 2: back']],
            'structured state' => [['order' => 42], [['order' => 42], 'Image 2: back']],
        ];
    }

    #[DataProvider('embeddingsAndClassificationErrorCases')]
    public function testEmbeddingsAndClassificationUseTheGatewayErrorHandling(string $operation, int $status, array $body, array $headers, string $exception, int $requests): void
    {
        Sleep::fake();

        Http::fake(['*' => Http::response($body, $status, $headers)]);

        $this->assertThrows(
            fn () => $operation === 'embeddings'
                ? Embeddings::for(['Hi'])->generate(provider: 'laravel-cloud')
                : Classification::of('Hi')->question('a', new Boolean('Is it?'))->classify(provider: 'laravel-cloud'),
            $exception,
        );

        Http::assertSentCount($requests);
    }

    /**
     * Provide gateway error cases across embeddings and classification.
     */
    public static function embeddingsAndClassificationErrorCases(): array
    {
        $cases = [
            'failed auth lockout' => [429, ['error' => ['code' => 'rate_limited']], [], InvalidApiKeyException::class, 1],
            'internal error' => [500, ['error' => ['code' => 'upstream_error']], ['Retry-After' => '1'], ProviderOverloadedException::class, 2],
            'out of credits' => [402, ['error' => ['code' => 'payment_required']], [], InsufficientCreditsException::class, 1],
        ];

        $dataset = [];

        foreach (['embeddings', 'classification'] as $operation) {
            foreach ($cases as $name => $arguments) {
                $dataset["{$operation} / {$name}"] = [$operation, ...$arguments];
            }
        }

        return $dataset;
    }

    /**
     * Create an Anthropic Messages response as the gateway returns it.
     */
    protected function anthropicResponse(string $text = 'Hello from Claude', string $model = 'arn:aws:bedrock:us-east-1::inference-profile/claude'): array
    {
        return [
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $model,
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
        ];
    }

    /**
     * Create an Open Responses response as the gateway returns it.
     */
    protected function responsesResponse(string $text = 'Hello from GPT', string $model = 'openai/gpt-5-4'): array
    {
        return [
            'id' => 'resp_1',
            'status' => 'completed',
            'model' => $model,
            'output' => [[
                'type' => 'message',
                'id' => 'msg_1',
                'role' => 'assistant',
                'status' => 'completed',
                'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]],
            ]],
            'usage' => ['input_tokens' => 4, 'output_tokens' => 2],
        ];
    }

    /**
     * Encode server-sent events.
     */
    protected function sse(array $events): string
    {
        return implode('', array_map(fn (array $event): string => 'data: ' . json_encode($event) . "\n\n", $events));
    }

    /**
     * Decode a recorded request body.
     */
    protected function body(Request $request): array
    {
        return json_decode($request->body(), true);
    }
}
