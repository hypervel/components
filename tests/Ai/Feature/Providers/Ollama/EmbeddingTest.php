<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature\Providers\Ollama;

use GuzzleHttp\Promise\PromiseInterface;
use Hypervel\Ai\Ai;
use Hypervel\Ai\Embeddings;
use Hypervel\Ai\Exceptions\ProviderOverloadedException;
use Hypervel\Ai\Exceptions\RateLimitedException;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Client\Request;
use Hypervel\Http\Client\RequestException;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\TestCase;
use RuntimeException;

use function array_fill;
use function array_key_exists;
use function json_decode;
use function str_ends_with;

class EmbeddingTest extends TestCase
{
    /**
     * Configure the local Ollama provider.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set('ai.providers.ollama.key', '');
        $app->make('config')->set('ai.providers.ollama.url', 'http://localhost:11434');
    }

    public function testEmbeddingsRequestIncludesModelAndInput(): void
    {
        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse()]);

        Embeddings::for(['Hello world'])->generate(provider: 'ollama', model: 'nomic-embed-text');

        Http::assertSent(function (Request $request): bool {
            $body = json_decode($request->body(), true);

            return $body['model'] === 'nomic-embed-text'
                && $body['input'] === ['Hello world']
                && str_ends_with($request->url(), '/api/embed');
        });
    }

    public function testEmbeddingsResponseIsCorrectlyParsed(): void
    {
        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse()]);

        $response = Embeddings::for(['Hello world'])->generate(provider: 'ollama', model: 'nomic-embed-text');

        $this->assertCount(1, $response->embeddings);
        $this->assertCount(3, $response->embeddings[0]);
        $this->assertSame(10, $response->usage->inputTokens);
        $this->assertSame('ollama', $response->meta->provider);
    }

    public function testMultipleInputsReturnMultipleEmbeddings(): void
    {
        Http::fake(['*' => Http::response([
            'model' => 'nomic-embed-text',
            'embeddings' => [
                [0.1, 0.2, 0.3],
                [0.4, 0.5, 0.6],
            ],
            'prompt_eval_count' => 20,
        ])]);

        $response = Embeddings::for(['Hello', 'World'])->generate(provider: 'ollama', model: 'nomic-embed-text');

        $this->assertCount(2, $response->embeddings);
    }

    public function testEmbeddingsRequestSendsBearerTokenWhenKeyIsSet(): void
    {
        config(['ai.providers.ollama' => [
            ...config('ai.providers.ollama'),
            'key' => 'test-key',
        ]]);

        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse()]);

        Embeddings::for(['Hello'])->generate(provider: 'ollama', model: 'nomic-embed-text');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-key'));
    }

    public function testEmbeddingsRequestSendsNoAuthorizationHeaderWhenKeyIsEmpty(): void
    {
        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse()]);

        Embeddings::for(['Hello'])->generate(provider: 'ollama', model: 'nomic-embed-text');

        Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('Authorization'));
    }

    public function testEmbeddingsRateLimitResponseThrowsRateLimitedException(): void
    {
        $this->expectException(RateLimitedException::class);
        Http::fake([
            'localhost:11434/*' => Http::response([
                'error' => 'rate limit exceeded',
            ], 429),
        ]);

        Embeddings::for(['Hello'])->generate(provider: 'ollama', model: 'nomic-embed-text');
    }

    public function testEmbeddingsOverloadedResponseThrowsProviderOverloadedException(): void
    {
        $this->expectException(ProviderOverloadedException::class);
        Http::fake([
            'localhost:11434/*' => Http::response([
                'error' => 'server overloaded',
            ], 503),
        ]);

        Embeddings::for(['Hello'])->generate(provider: 'ollama', model: 'nomic-embed-text');
    }

    public function testEmbeddingsHttpErrorResponseThrowsRequestException(): void
    {
        $this->expectException(RequestException::class);
        Http::fake([
            'localhost:11434/*' => Http::response([
                'error' => 'model not found',
            ], 400),
        ]);

        Embeddings::for(['Hello'])->generate(provider: 'ollama', model: 'nomic-embed-text');
    }

    public function testEmbeddingsRequestIncludesProviderOptionsInTheRequestBody(): void
    {
        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse()]);

        Embeddings::for(['Hello'])
            ->withProviderOptions(['truncate' => false, 'keep_alive' => '5m'])
            ->generate(provider: 'ollama', model: 'nomic-embed-text');

        Http::assertSent(function (Request $request): bool {
            $body = json_decode($request->body(), true);

            return $body['truncate'] === false
                && $body['keep_alive'] === '5m'
                && $body['model'] === 'nomic-embed-text';
        });
    }

    public function testEmbeddingsRequestOmitsDimensionsWhenNoneAreConfigured(): void
    {
        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse()]);

        Embeddings::for(['Hello'])->generate(provider: 'ollama', model: 'qwen3-embedding:0.6b');

        Http::assertSent(function (Request $request): bool {
            $body = json_decode($request->body(), true);

            return $body['model'] === 'qwen3-embedding:0.6b'
                && ! array_key_exists('dimensions', $body);
        });
    }

    public function testAnotherModelUsesItsNativeSizeEvenWhenTheDefaultHasConfiguredDimensions(): void
    {
        config([
            'ai.caching.embeddings.store' => 'array',
            'ai.providers.ollama.models.embeddings.dimensions' => 1024,
        ]);
        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse()]);

        Embeddings::for(['Hello'])->cache()->generate(provider: 'ollama', model: 'qwen3-embedding:0.6b');

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('dimensions', json_decode($request->body(), true)));
    }

    public function testEmbeddingsRequestSendsTheConfiguredDimensions(): void
    {
        config([
            'ai.providers.ollama.models.embeddings.default' => 'qwen3-embedding:0.6b',
            'ai.providers.ollama.models.embeddings.dimensions' => 1024,
        ]);

        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse(1024)]);

        Embeddings::for(['Hello'])->generate(provider: 'ollama', model: 'qwen3-embedding:0.6b');

        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['dimensions'] === 1024);
    }

    public function testEmbeddingsRequestSendsExplicitDimensions(): void
    {
        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse(512)]);

        Embeddings::for(['Hello'])->dimensions(512)->generate(provider: 'ollama', model: 'nomic-embed-text');

        Http::assertSent(fn (Request $request): bool => json_decode($request->body(), true)['dimensions'] === 512);
    }

    public function testEmbeddingsRequestOmitsDimensionsWhenAnExplicitModelIsPassed(): void
    {
        Http::fake(['*' => $this->fakeOllamaEmbeddingsResponse()]);

        Ai::instance('ollama')->embeddings(['Hello'], model: 'qwen3-embedding:0.6b');

        Http::assertSent(function (Request $request): bool {
            $body = json_decode($request->body(), true);

            return $body['model'] === 'qwen3-embedding:0.6b'
                && ! array_key_exists('dimensions', $body);
        });
    }

    public function testAutomaticEmbeddingFakesRequireDimensionsWhenTheModelDimensionsAreUnknown(): void
    {
        Embeddings::fake();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to generate fake embeddings without positive dimensions');

        Embeddings::for(['Hello'])->generate(provider: 'ollama', model: 'qwen3-embedding:0.6b');
    }

    /**
     * Create an embeddings response.
     */
    protected function fakeOllamaEmbeddingsResponse(int $dimensions = 3): PromiseInterface
    {
        return Http::response([
            'model' => 'nomic-embed-text',
            'embeddings' => [array_fill(0, $dimensions, 0.1)],
            'prompt_eval_count' => 10,
        ]);
    }
}
