<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature;

use DomainException;
use Generator;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Ai\AiManager;
use Hypervel\Ai\Contracts\Conversational;
use Hypervel\Ai\Contracts\ConversationStore;
use Hypervel\Ai\Events\AgentFailedOver;
use Hypervel\Ai\Events\AgentStreamed;
use Hypervel\Ai\Exceptions\InsufficientCreditsException;
use Hypervel\Ai\Exceptions\InvalidApiKeyException;
use Hypervel\Ai\Exceptions\ProviderOverloadedException;
use Hypervel\Ai\Exceptions\RateLimitedException;
use Hypervel\Ai\Messages\UserMessage;
use Hypervel\Ai\Prompts\AgentPrompt;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Ai\Responses\StreamedAgentResponse;
use Hypervel\Ai\Streaming\Events\TextDelta;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Http\Client\RequestException;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Facades\Http;
use Hypervel\Support\Sleep;
use Hypervel\Support\Str;
use Hypervel\Tests\Ai\Fixtures\Agents\AssistantAgent;
use Hypervel\Tests\Ai\Fixtures\Agents\RememberingAssistantAgent;
use Hypervel\Tests\Ai\Fixtures\ConversationStores\InMemoryConversationStore;
use Hypervel\Tests\Ai\Fixtures\Providers\FakeStreamingProvider;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function array_column;
use function iterator_to_array;
use function strstr;

class AgentStreamFailoverTest extends TestCase
{
    #[DataProvider('streamTimeouts')]
    public function testStreamFailsOverOnAReadTimeoutOnlyBeforeItsFirstEvent(string $driver, bool $sendEvent, Throwable $timeout, int $expectedRequests): void
    {
        config([
            'ai.providers.primary' => ['driver' => $driver, 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);

        $firstChunk = strstr(fakeGroqStreamBodyForStreamFailover(), "\n\n", true) . "\n\n";
        $stream = FnStream::decorate(new NoSeekStream(Utils::streamFor('')), [
            'eof' => static fn (): bool => false,
            'read' => static function () use (&$sendEvent, $firstChunk, $timeout): string {
                if ($sendEvent) {
                    $sendEvent = false;

                    return $firstChunk;
                }

                throw $timeout;
            },
        ]);

        $requests = 0;
        Http::fake(function () use (&$requests, $driver, $stream) {
            return ++$requests === 1
                ? Create::promiseFor(new PsrResponse(200, ['Content-Type' => $driver === 'bedrock' ? 'application/vnd.amazon.eventstream' : 'text/event-stream'], $stream))
                : Http::response(fakeGroqStreamBodyForStreamFailover());
        });

        $response = (new AssistantAgent)->stream('Hello', provider: ['primary', 'backup']);

        if ($expectedRequests === 1) {
            $this->assertThrows(fn () => iterator_to_array($response, false), fn (Throwable $e): bool => $e === $timeout);
        } else {
            iterator_to_array($response, false);

            $this->assertSame('Hello', $response->text);
        }

        $this->assertSame($expectedRequests, $requests);
    }

    /**
     * Provide stream failures before and after a provider delivers its first event.
     */
    public static function streamTimeouts(): array
    {
        $idle = new TimeoutException('The provider stream timed out.');
        $request = new PsrRequest('POST', 'https://provider.test/chat');
        $response = new PsrResponse(200);

        return [
            'idle before first event' => ['groq', false, $idle, 2],
            'idle after first event' => ['groq', true, $idle, 1],
            'Bedrock before first event' => ['bedrock', false, $idle, 2],
            'Cohere before first event' => ['cohere', false, $idle, 2],
            'transfer deadline' => ['groq', false, new ResponseTimeoutException('Deadline exceeded.', $request, $response), 2],
            'canceled transfer' => ['groq', false, new ResponseTimeoutException('Transfer interrupted.', $request, $response, new CanceledException), 1],
        ];
    }

    #[DataProvider('unreadableErrorBodies')]
    public function testStreamUsesTheHttpStatusWhenTheErrorBodyCannotBeRead(string $driver, int $status, Throwable $failure, ?string $expected): void
    {
        config([
            'ai.providers.primary' => ['driver' => $driver, 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);
        Event::fake([AgentFailedOver::class]);
        $body = FnStream::decorate(new NoSeekStream(Utils::streamFor('')), [
            'getContents' => static fn () => throw $failure,
        ]);
        Http::fakeSequence()
            ->pushResponse(Create::promiseFor(new PsrResponse($status, [], $body)))
            ->push(fakeGroqStreamBodyForStreamFailover());

        $stream = (new AssistantAgent)->stream('Hello', provider: ['primary', 'backup']);

        if ($expected === InsufficientCreditsException::class) {
            iterator_to_array($stream, false);
            $this->assertSame('Hello', $stream->text);
            Event::assertDispatched(AgentFailedOver::class, fn (AgentFailedOver $event) => $event->exception instanceof InsufficientCreditsException);
            Http::assertSentCount(2);
        } else {
            $this->assertThrows(
                fn () => iterator_to_array($stream, false),
                fn (Throwable $caught) => $expected === null ? $caught === $failure : $caught::class === $expected,
            );
            Http::assertSentCount(1);
        }
    }

    /**
     * Provide HTTP rejections and failures encountered while reading their streamed bodies.
     */
    public static function unreadableErrorBodies(): array
    {
        $timeout = new TimeoutException('Read timed out.');
        $request = new PsrRequest('POST', 'https://provider.test/chat');
        $callback = new ResponseException('Trailer callback failed.', $request, new PsrResponse(429), new DomainException('Invalid trailer.'));

        return [
            'invalid key' => ['laravel-cloud', 401, $timeout, InvalidApiKeyException::class],
            'forbidden' => ['gemini', 403, $timeout, RequestException::class],
            'credits' => ['laravel-cloud', 402, new ResponseTimeoutException('Transfer timed out.', $request, new PsrResponse(402)), InsufficientCreditsException::class],
            'plain stream read failure' => ['laravel-cloud', 402, new RuntimeException('Unable to read stream contents'), InsufficientCreditsException::class],
            'trailer callback' => ['laravel-cloud', 429, $callback, null],
            'wrapped cancellation' => ['laravel-cloud', 402, new TimeoutException('Read interrupted.', 0, new CanceledException), null],
        ];
    }

    /**
     * @param class-string<Throwable> $expected
     */
    #[TestWith([429, 'ThrottlingException', RateLimitedException::class], 'throttling header')]
    #[TestWith([429, null, RateLimitedException::class], 'throttling without an error type')]
    #[TestWith([503, null, ProviderOverloadedException::class], 'unavailable without an error type')]
    public function testBedrockFailsOverWhenItsErrorBodyCannotBeRead(int $status, ?string $errorType, string $expected): void
    {
        config([
            'ai.providers.primary' => ['driver' => 'bedrock', 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);
        Event::fake([AgentFailedOver::class]);
        $timeout = new TimeoutException('Read timed out.');
        $body = FnStream::decorate(new NoSeekStream(Utils::streamFor('')), [
            'eof' => static fn (): bool => false,
            'read' => static fn () => throw $timeout,
            'getContents' => static fn () => throw $timeout,
        ]);
        Http::preventStrayRequests();
        $headers = $errorType === null ? [] : ['X-Amzn-Errortype' => $errorType];
        Http::fake([
            'bedrock-runtime.*' => Create::promiseFor(new PsrResponse($status, $headers, $body)),
            'api.groq.com/*' => Http::response(fakeGroqStreamBodyForStreamFailover()),
        ]);

        $stream = (new AssistantAgent)->stream('Hello', provider: ['primary', 'backup']);
        iterator_to_array($stream, false);

        $this->assertSame('Hello', $stream->text);
        Event::assertDispatched(AgentFailedOver::class, fn (AgentFailedOver $event) => $event->exception instanceof $expected);
    }

    public function testStreamFailsOverToNextProviderWhenPrimaryIsRateLimited(): void
    {
        Event::fake();

        config([
            'ai.providers.primary' => ['driver' => 'groq', 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);

        Http::preventStrayRequests();

        Http::fakeSequence()
            ->push(status: 429)
            ->push(fakeGroqStreamBodyForStreamFailover(), 200);

        $response = (new AssistantAgent)->stream(
            'Hello',
            provider: ['primary', 'backup'],
        );

        $events = [];

        foreach ($response as $event) {
            $events[] = $event;
        }

        $this->assertTrue(collect($events)->whereInstanceOf(TextDelta::class)->isNotEmpty());
        $this->assertSame('Hello', $response->text);

        Event::assertDispatched(AgentFailedOver::class);

        Event::assertDispatched(AgentStreamed::class, fn (AgentStreamed $event): bool => $event->invocationId === $response->invocationId);
    }

    public function testStreamRetriesARateLimitedProviderAfterItsRetryAfterDelayBeforeFailingOver(): void
    {
        Event::fake();
        Sleep::fake();

        config([
            'ai.providers.primary' => ['driver' => 'groq', 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);

        Http::preventStrayRequests();

        Http::fakeSequence()
            ->push(status: 429, headers: ['Retry-After' => '1'])
            ->push(fakeGroqStreamBodyForStreamFailover(), 200);

        $response = (new AssistantAgent)->stream(
            'Hello',
            provider: ['primary', 'backup'],
        );

        foreach ($response as $_);

        $this->assertSame('Hello', $response->text);

        Sleep::assertSequence([Sleep::for(1)->seconds()]);
        Event::assertNotDispatched(AgentFailedOver::class);
    }

    public function testStreamThrowsLastExceptionWhenAllProvidersFail(): void
    {
        Event::fake();

        config([
            'ai.providers.primary' => ['driver' => 'groq', 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);

        Http::preventStrayRequests();

        Http::fakeSequence()
            ->push(status: 429)
            ->push(status: 429);

        $response = (new AssistantAgent)->stream(
            'Hello',
            provider: ['primary', 'backup'],
        );

        $this->assertThrows(function () use ($response): void {
            foreach ($response as $_);
        }, RateLimitedException::class);
    }

    public function testStreamThenCallbackIsInvokedAfterFailover(): void
    {
        Event::fake();

        config([
            'ai.providers.primary' => ['driver' => 'groq', 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);

        Http::preventStrayRequests();

        Http::fakeSequence()
            ->push(status: 429)
            ->push(fakeGroqStreamBodyForStreamFailover(), 200);

        $response = (new AssistantAgent)->stream(
            'Hello',
            provider: ['primary', 'backup'],
        );

        $thenResponse = null;

        $response->then(function (StreamedAgentResponse $response) use (&$thenResponse): void {
            $thenResponse = $response;
        });

        foreach ($response as $_);

        $this->assertInstanceOf(StreamedAgentResponse::class, $thenResponse);
        $this->assertSame('Hello', $thenResponse->text);
        $this->assertSame('backup', $thenResponse->meta->provider);
    }

    public function testStreamDoesNotFailOverWhenPrimarySucceeds(): void
    {
        Event::fake();

        config([
            'ai.providers.primary' => ['driver' => 'groq', 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);

        Http::preventStrayRequests();

        Http::fakeSequence()
            ->push(fakeGroqStreamBodyForStreamFailover(), 200);

        $response = (new AssistantAgent)->stream(
            'Hello',
            provider: ['primary', 'backup'],
        );

        foreach ($response as $_);

        $this->assertSame('Hello', $response->text);

        Event::assertNotDispatched(AgentFailedOver::class);
    }

    public function testSingleProviderStreamDoesNotDispatchFailoverEventWhenRateLimited(): void
    {
        Event::fake();

        config([
            'ai.providers.primary' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);

        Http::preventStrayRequests();

        Http::fakeSequence()
            ->push(status: 429);

        $response = (new AssistantAgent)->stream(
            'Hello',
            provider: 'primary',
        );

        $this->assertThrows(function () use ($response): void {
            foreach ($response as $_);
        }, RateLimitedException::class);

        Event::assertNotDispatched(AgentFailedOver::class);
    }

    public function testStreamDoesNotFailOverWhenPrimaryEmitsEventThenThrows(): void
    {
        Event::fake();

        $manager = app(AiManager::class);

        $manager->extend('mid_stream_failing', fn (Container $app, array $config): FakeStreamingProvider => new FakeStreamingProvider(
            $config,
            $app->make(Dispatcher::class),
            fn (FakeStreamingProvider $provider, AgentPrompt $prompt): StreamableAgentResponse => new StreamableAgentResponse(
                (string) Str::uuid7(),
                function (): Generator {
                    yield (new TextDelta('m1', 'm1', 'partial', 0))->withInvocationId('inner-fail');

                    throw RateLimitedException::forProvider('mid_stream_failing');
                },
                new Meta($provider->name(), $prompt->model),
            ),
        ));

        $manager->extend('working_backup', fn (Container $app, array $config): FakeStreamingProvider => new FakeStreamingProvider(
            $config,
            $app->make(Dispatcher::class),
            fn (FakeStreamingProvider $provider, AgentPrompt $prompt): StreamableAgentResponse => new StreamableAgentResponse(
                (string) Str::uuid7(),
                function (): Generator {
                    yield (new TextDelta('m2', 'm2', 'World', 0))->withInvocationId('inner-success');
                },
                new Meta($provider->name(), $prompt->model),
            ),
        ));

        config([
            'ai.providers.primary' => ['driver' => 'mid_stream_failing'],
            'ai.providers.backup' => ['driver' => 'working_backup'],
        ]);

        $response = (new AssistantAgent)->stream(
            'Hello',
            provider: ['primary', 'backup'],
        );

        $this->assertThrows(function () use ($response): void {
            foreach ($response as $_);
        }, RateLimitedException::class);

        Event::assertNotDispatched(AgentFailedOver::class);
    }

    public function testStreamDoesNotFailOverWhenPrimaryThrowsNonFailoverableException(): void
    {
        Event::fake();

        $manager = app(AiManager::class);
        $backupStreamed = false;

        $manager->extend('malformed_stream', fn (Container $app, array $config): FakeStreamingProvider => new FakeStreamingProvider(
            $config,
            $app->make(Dispatcher::class),
            fn (FakeStreamingProvider $provider, AgentPrompt $prompt): StreamableAgentResponse => new StreamableAgentResponse(
                (string) Str::uuid7(),
                function (): void {
                    throw new InvalidArgumentException('Malformed stream response.');
                },
                new Meta($provider->name(), $prompt->model),
            ),
        ));

        $manager->extend('backup_after_malformed_stream', fn (Container $app, array $config): FakeStreamingProvider => new FakeStreamingProvider(
            $config,
            $app->make(Dispatcher::class),
            function (FakeStreamingProvider $provider, AgentPrompt $prompt) use (&$backupStreamed): StreamableAgentResponse {
                $backupStreamed = true;

                return new StreamableAgentResponse(
                    (string) Str::uuid7(),
                    function (): Generator {
                        yield (new TextDelta('m2', 'm2', 'World', 0))->withInvocationId('inner-success');
                    },
                    new Meta($provider->name(), $prompt->model),
                );
            },
        ));

        config([
            'ai.providers.primary' => ['driver' => 'malformed_stream'],
            'ai.providers.backup' => ['driver' => 'backup_after_malformed_stream'],
        ]);

        $response = (new AssistantAgent)->stream(
            'Hello',
            provider: ['primary', 'backup'],
        );

        $this->assertThrows(function () use ($response): void {
            foreach ($response as $_);
        }, InvalidArgumentException::class, 'Malformed stream response.');

        $this->assertFalse($backupStreamed);

        Event::assertNotDispatched(AgentFailedOver::class);
    }

    public function testStreamConversationStateSurvivesFailover(): void
    {
        $store = new InMemoryConversationStore;
        $this->app->instance(ConversationStore::class, $store);

        config([
            'ai.providers.primary' => ['driver' => 'groq', 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);

        Http::preventStrayRequests();

        Http::fakeSequence()
            ->push(status: 429)
            ->push(fakeGroqStreamBodyForStreamFailover(), 200);

        $user = (object) ['id' => 'user-1'];
        $existingConversationId = 'existing-conv-1';

        $agent = new class extends RememberingAssistantAgent implements Conversational {
            public int $historyReads = 0;

            /**
             * Add application-owned context to the remembered history.
             */
            public function messages(): iterable
            {
                ++$this->historyReads;

                return [new UserMessage('History ' . $this->currentConversation())];
            }
        };
        $response = $agent->continue($existingConversationId, $user)->stream('Hello', provider: ['primary', 'backup']);
        $otherUser = (object) ['id' => 'user-2'];
        $agent->continue('other-conversation', $otherUser);

        $thenResponse = null;

        $response->then(function (StreamedAgentResponse $response) use (&$thenResponse): void {
            $thenResponse = $response;
        });

        foreach ($response as $_);

        $this->assertSame($existingConversationId, $thenResponse->conversationId);
        $this->assertSame($user, $thenResponse->conversationUser);
        $this->assertSame('other-conversation', $agent->currentConversation());
        $this->assertSame($otherUser, $agent->conversationParticipant());
        $this->assertSame(1, $agent->historyReads);
        Http::assertSentCount(2);

        foreach (Http::recorded() as [$request]) {
            $this->assertContains('History existing-conv-1', array_column($request['messages'], 'content'));
        }

        $this->assertNotNull($response->userMessageId);
        $this->assertNotNull($response->assistantMessageId);
        $this->assertSame('user', collect($store->messages)->firstWhere('id', $response->userMessageId)['role']);
        $this->assertSame('assistant', collect($store->messages)->firstWhere('id', $response->assistantMessageId)['role']);
    }

    public function testFirstTurnStreamFailoverPersistsItsReservedConversation(): void
    {
        $store = new InMemoryConversationStore;
        $this->app->instance(ConversationStore::class, $store);

        config([
            'ai.providers.primary' => ['driver' => 'groq', 'key' => 'test-key'],
            'ai.providers.backup' => ['driver' => 'groq', 'key' => 'test-key'],
        ]);

        Http::preventStrayRequests();

        Http::fakeSequence()
            ->push(status: 429)
            ->push(fakeGroqStreamBodyForStreamFailover(), 200);

        $user = (object) ['id' => 'user-1'];
        $agent = (new RememberingAssistantAgent)->forUser($user);
        $response = $agent->stream('Hello', provider: ['primary', 'backup']);
        $otherUser = (object) ['id' => 'user-2'];
        $agent->forUser($otherUser);

        foreach ($response as $_);

        $this->assertCount(1, $store->conversations);
        $this->assertArrayHasKey($response->conversationId, $store->conversations);
        $this->assertSame($user, $response->conversationUser);
        $this->assertNull($agent->currentConversation());
        $this->assertSame($otherUser, $agent->conversationParticipant());
        $this->assertSame([$response->conversationId], collect($store->messages)->pluck('conversation_id')->unique()->all());
    }
}

function fakeGroqStreamBodyForStreamFailover(): string
{
    $chunks = [
        '{"id":"chatcmpl-1","object":"chat.completion.chunk","created":1,"model":"test","choices":[{"index":0,"delta":{"role":"assistant","content":""},"finish_reason":null}]}',
        '{"id":"chatcmpl-1","object":"chat.completion.chunk","created":1,"model":"test","choices":[{"index":0,"delta":{"content":"Hello"},"finish_reason":null}]}',
        '{"id":"chatcmpl-1","object":"chat.completion.chunk","created":1,"model":"test","choices":[{"index":0,"delta":{},"finish_reason":"stop"}],"usage":{"prompt_tokens":5,"completion_tokens":1,"total_tokens":6}}',
    ];

    $body = '';

    foreach ($chunks as $chunk) {
        $body .= "data: {$chunk}\n\n";
    }

    return $body . "data: [DONE]\n\n";
}
