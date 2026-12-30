<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Feature;

use Closure;
use Hypervel\Ai\Ai;
use Hypervel\Ai\Contracts\Gateway\Gateway;
use Hypervel\Ai\Contracts\Providers\EmbeddingProvider;
use Hypervel\Ai\Embeddings;
use Hypervel\Ai\Exceptions\EmbeddingsCountMismatchException;
use Hypervel\Ai\PendingResponses\PendingEmbeddingsGeneration;
use Hypervel\Ai\Providers\Concerns\GeneratesEmbeddings;
use Hypervel\Ai\Providers\Concerns\HasEmbeddingGateway;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\Usage;
use Hypervel\Ai\Responses\EmbeddingsResponse;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Http\Client\Request;
use Hypervel\Http\Client\Response;
use Hypervel\Support\Facades\Http;
use Hypervel\Tests\Ai\TestCase;
use InvalidArgumentException;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;

use function array_diff_key;
use function array_fill;
use function array_flip;
use function array_map;
use function array_replace;
use function count;
use function crc32;

function fakeCohereEmbedding(string $text): array
{
    return [crc32($text), 0.5];
}

class EmbeddingsCacheTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * Configure the embedding provider and cache.
     */
    protected function defineEnvironment(Application $app): void
    {
        $app->make('config')->set([
            'ai.providers.cohere' => ['driver' => 'cohere', 'key' => 'test-key'],
            'ai.providers.cohere.models.embeddings.dimensions' => 2,
            'ai.providers.cache-test' => ['driver' => 'cache-test', 'key' => 'test-key'],
            'ai.default_for_embeddings' => 'cohere',
            'ai.caching.embeddings.store' => 'array',
            'cache.stores.array.serialize' => true,
        ]);
    }

    /**
     * Prepare the embedding response fake.
     */
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([
            'api.cohere.com/*' => fn (Request $request) => Http::response([
                'embeddings' => ['float' => array_map(fakeCohereEmbedding(...), $request->data()['texts'])],
                'meta' => ['billed_units' => ['input_tokens' => count($request->data()['texts'])]],
            ]),
        ]);
    }

    public function testCacheIsUsedWhenEnabledExplicitly(): void
    {
        Embeddings::for(['Hello'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['Hello'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());
    }

    #[DataProvider('cacheModes')]
    public function testOnlyFreshlyGeneratedEmbeddingsExposeARawResponse(bool $individually): void
    {
        $fresh = Embeddings::for(['a'])->cache(3600, individually: $individually)->generate(provider: 'cohere', model: 'embed-v4.0');
        $partial = Embeddings::for(['b', 'a'])->cache(3600, individually: $individually)->generate(provider: 'cohere', model: 'embed-v4.0');
        $cached = Embeddings::for(['b', 'a'])->cache(3600, individually: $individually)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertInstanceOf(Response::class, $fresh->raw);
        $this->assertInstanceOf(Response::class, $partial->raw);
        $this->assertSame($individually ? 1 : 2, $partial->raw->json('meta.billed_units.input_tokens'));
        $this->assertNull($cached->raw);
    }

    public function testCacheIsUsedWhenEnabledGloballyViaConfig(): void
    {
        config(['ai.caching.embeddings.cache' => true]);

        Embeddings::for(['Hello'])->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['Hello'])->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());
    }

    public function testAnotherModelCannotReuseACachedVectorByInheritingTheDefaultWidth(): void
    {
        Embeddings::for(['Hello'])->dimensions(2)->cache()->generate('cohere', 'embed-english-v3.0');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('dimensions()');

        Embeddings::for(['Hello'])->cache()->generate('cohere', 'embed-english-v3.0');
    }

    public function testConfiguredLifetimeIsCheckedBeforeServingACacheHit(): void
    {
        config(['ai.caching.embeddings.cache' => true, 'ai.caching.embeddings.seconds' => 0]);
        Embeddings::for(['Hello'])->cache(60)->cache(individually: true)->generate();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ai.caching.embeddings.seconds');
        Embeddings::for(['Hello'])->generate();
    }

    public function testCacheModeAndLifetimeCanBeSetIndependentlyAndReset(): void
    {
        config(['ai.caching.embeddings.individually' => true, 'ai.caching.embeddings.seconds' => 10]);
        $request = Embeddings::for(['a', 'a'])->cache(individually: false)->cache(60);
        $this->assertSame(2, $request->generate()->usage->inputTokens);

        $request->cache(0)->cache();
        $this->assertSame(1, $request->generate()->usage->inputTokens);
        $this->travel(11)->seconds();
        $this->assertSame(1, $request->generate()->usage->inputTokens);
    }

    public function testZeroCacheSecondsBypassesAnExistingCachedEntry(): void
    {
        Embeddings::for(['Hello'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());

        Embeddings::for(['Hello'])->cache(0)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(2, Http::recorded());
    }

    public function testNegativeCacheSecondsBypassesAnExistingCachedEntry(): void
    {
        Embeddings::for(['Hello'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());

        Embeddings::for(['Hello'])->cache(-1)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(2, Http::recorded());
    }

    public function testToEmbeddingsHonorsCacheFalseEvenWhenEnabledGlobally(): void
    {
        config(['ai.caching.embeddings.cache' => true]);

        str('hello world')->toEmbeddings(provider: 'cohere', model: 'embed-v4.0', cache: false);
        str('hello world')->toEmbeddings(provider: 'cohere', model: 'embed-v4.0', cache: false);

        $this->assertCount(2, Http::recorded());
    }

    public function testInputsThatDifferOnlyInTheirBoundariesDoNotShareACacheEntry(): void
    {
        Embeddings::for(['a-b', 'c'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['a', 'b-c'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(2, Http::recorded());
    }

    public function testIdenticalStringInputsStillShareACacheEntry(): void
    {
        Embeddings::for(['a-b', 'c'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['a-b', 'c'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());
    }

    public function testReorderedStringInputsDoNotShareACacheEntry(): void
    {
        Embeddings::for(['a', 'b'])->cache(3600, individually: false)->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['b', 'a'])->cache(3600, individually: false)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(2, Http::recorded());
    }

    public function testInputsCanOptOutOfIndividualCaching(): void
    {
        Embeddings::for(['a', 'b'])->cache(3600, individually: false)->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['b'])->cache(3600, individually: false)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(2, Http::recorded());
    }

    public function testEachInputIsCachedIndividuallyWhenOptedIn(): void
    {
        Embeddings::for(['a', 'b'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $response = Embeddings::for(['b'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());
        $this->assertEquals([fakeCohereEmbedding('b')], $response->embeddings);
    }

    public function testIndividualCachingCanBeEnabledGloballyViaConfig(): void
    {
        config([
            'ai.caching.embeddings.cache' => true,
            'ai.caching.embeddings.individually' => true,
        ]);

        Embeddings::for(['a', 'b'])->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['b'])->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());
    }

    public function testIndividualCachingIsEnabledWhenTheConfigValueIsMissing(): void
    {
        config(['ai.caching.embeddings' => [
            'cache' => false,
            'store' => 'array',
        ]]);

        Embeddings::for(['a', 'b'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['b'])->cache(3600)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());
    }

    public function testFullyIndividuallyCachedRequestsAreServedInAnyInputOrderWithoutAProviderCall(): void
    {
        Embeddings::for(['a', 'b'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $response = Embeddings::for(['b', 'a'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());
        $this->assertSame(0, $response->usage->inputTokens);
        $this->assertSame('cohere', $response->meta->provider);
        $this->assertSame('embed-v4.0', $response->meta->model);
        $this->assertEquals([fakeCohereEmbedding('b'), fakeCohereEmbedding('a')], $response->embeddings);
    }

    public function testPartiallyCachedRequestsOnlyGenerateEmbeddingsForTheUncachedInputs(): void
    {
        Embeddings::for(['a', 'b'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $response = Embeddings::for(['c', 'a', 'd', 'c', 'a'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(2, Http::recorded());

        [$request] = Http::recorded()[1];

        $this->assertSame(['c', 'd'], $request->data()['texts']);
        $this->assertSame(2, $response->usage->inputTokens);
        $this->assertEquals([
            fakeCohereEmbedding('c'),
            fakeCohereEmbedding('a'),
            fakeCohereEmbedding('d'),
            fakeCohereEmbedding('c'),
            fakeCohereEmbedding('a'),
        ], $response->embeddings);
    }

    public function testEmbeddingsGeneratedByAPartiallyCachedRequestAreCachedIndividually(): void
    {
        Embeddings::for(['a'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['a', 'b'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['b'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(2, Http::recorded());
    }

    public function testDuplicateInputsResolveToTheSameIndividualCacheEntry(): void
    {
        $response = Embeddings::for(['a', 'a'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertSame(['a'], Http::recorded()[0][0]->data()['texts']);
        $this->assertSame(1, $response->usage->inputTokens);
        $this->assertEquals([fakeCohereEmbedding('a'), fakeCohereEmbedding('a')], $response->embeddings);

        Embeddings::for(['a'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());
    }

    #[DataProvider('cacheModes')]
    public function testCachingThrowsWhenTheProviderReturnsAMismatchedEmbeddingCount(bool $individually): void
    {
        Embeddings::fake([
            [[0.1, 0.2, 0.3]],
        ]);

        $this->expectException(EmbeddingsCountMismatchException::class);
        $this->expectExceptionMessage('Provider returned 1 embeddings for 2 inputs.');
        Embeddings::for(['a', 'b'])->cache(3600, individually: $individually)->generate(provider: 'cohere', model: 'embed-v4.0');
    }

    #[DataProvider('cacheModes')]
    public function testCachingRejectsUnencodableVectors(bool $individually): void
    {
        $this->useCustomProvider(static fn () => new EmbeddingsResponse([[INF]], new Usage, new Meta));

        $this->expectException(JsonException::class);
        Embeddings::for(['a'])->cache(individually: $individually)->generate('cache-test');
    }

    public function testIndividuallyCachedInputsDoNotShareEntriesWithBatchCachedInputs(): void
    {
        Embeddings::for(['a'])->cache(3600, individually: false)->generate(provider: 'cohere', model: 'embed-v4.0');
        Embeddings::for(['a'])->cache(3600, individually: true)->generate(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(2, Http::recorded());
    }

    public function testToEmbeddingsUsesCacheWhenEnabledGlobally(): void
    {
        config(['ai.caching.embeddings.cache' => true]);

        str('hello world')->toEmbeddings(provider: 'cohere', model: 'embed-v4.0');
        str('hello world')->toEmbeddings(provider: 'cohere', model: 'embed-v4.0');

        $this->assertCount(1, Http::recorded());
    }

    #[DataProvider('cacheModes')]
    public function testCustomProviderCacheRestoresVectorsAndMetadata(bool $individually): void
    {
        $vector = [0.5, -0.25, 3, 1.0];
        $calls = 0;
        $this->useCustomProvider(function (array $inputs) use ($vector, &$calls): EmbeddingsResponse {
            ++$calls;

            return new EmbeddingsResponse(array_fill(0, count($inputs), $vector), new Usage(5), new Meta('cache-test', 'embedding-model'));
        });

        $first = Embeddings::for(['hello'])->cache(individually: $individually)->generate('cache-test');
        $cached = Embeddings::for(['hello'])->cache(individually: $individually)->generate('cache-test');

        $this->assertSame($first->embeddings, $cached->embeddings);
        $this->assertSame(0, $cached->usage->inputTokens);
        $this->assertSame('cache-test', $cached->meta->provider);
        $this->assertSame('embedding-model', $cached->meta->model);
        $this->assertSame(1, $calls);
    }

    public function testDefaultCacheDurationMatchesTheShippedConfiguration(): void
    {
        $this->assertSame(PendingEmbeddingsGeneration::DEFAULT_CACHE_SECONDS, config('ai.caching.embeddings.seconds'));
    }

    #[DataProvider('cacheModes')]
    public function testResolvedAccountsAndScopesDoNotShareEntries(bool $individually): void
    {
        $configuration = ['key' => 'first-key', 'url' => 'https://first.example.com', 'headers' => ['Authorization' => 'first-account']];
        Ai::resolveProviderConfigUsing(static function (string $name, array $base) use (&$configuration): array {
            return array_replace($base, $configuration);
        });
        Ai::resolveEmbeddingsCacheScopeUsing(static fn (): ?string => CoroutineContext::get('ai-test.cache-scope'));
        $calls = 0;
        $this->useCustomProvider(function () use (&$calls): EmbeddingsResponse {
            return new EmbeddingsResponse([[++$calls]], new Usage(1), new Meta('cache-test', 'embedding-model'));
        });
        $generate = fn (): EmbeddingsResponse => Embeddings::for(['hello'])->cache(individually: $individually)->generate('cache-test');

        $this->assertSame([[1]], $generate()->embeddings);
        $configuration['key'] = 'second-key';
        $this->assertSame([[2]], $generate()->embeddings);
        $configuration['url'] = 'https://second.example.com';
        $this->assertSame([[3]], $generate()->embeddings);
        $configuration['headers']['Authorization'] = 'second-account';
        $this->assertSame([[4]], $generate()->embeddings);
        CoroutineContext::set('ai-test.cache-scope', 'account-one');
        $this->assertSame([[5]], $generate()->embeddings);
        CoroutineContext::set('ai-test.cache-scope', 'account-two');
        $this->assertSame([[6]], $generate()->embeddings);
        CoroutineContext::forget('ai-test.cache-scope');
        $this->assertSame([[4]], $generate()->embeddings);
        $this->assertSame(6, $calls);
    }

    /**
     * Provide both supported caching modes.
     */
    public static function cacheModes(): array
    {
        return ['individual' => [true], 'whole response' => [false]];
    }

    public function testSameNameOnDemandProvidersRetainTheirOwnCacheIdentity(): void
    {
        $gateway = Double::for(Gateway::class)->strict();
        $gateway->expects('generateEmbeddings')->times(2)->resolves(
            fn (EmbeddingProvider $provider): EmbeddingsResponse => new EmbeddingsResponse(
                [[$provider->providerCredentials()['key'] === 'first-key' ? 1 : 2]],
                new Usage(1),
                new Meta($provider->name(), 'embedding-model')
            )
        );
        Ai::extend('cache-test', function (Application $app, array $config) use ($gateway): EmbeddingProvider {
            return new EmbeddingsCacheProvider($gateway, $config, $app->make('events'));
        });
        $first = Ai::build(['name' => 'dynamic', 'driver' => 'cache-test', 'key' => 'first-key']);
        $second = Ai::build(['name' => 'dynamic', 'driver' => 'cache-test', 'key' => 'second-key']);

        foreach ([$first, $second, $first] as $provider) {
            $response = Embeddings::for(['hello'])->cache()->generate($provider);
            $this->assertSame([[$provider === $first ? 1 : 2]], $response->embeddings);
        }
    }

    public function testDisabledCachingDoesNotResolveCacheScope(): void
    {
        Ai::resolveEmbeddingsCacheScopeUsing(function (): ?string {
            $this->fail('Disabled caching must not resolve a cache scope.');
        });
        $this->useCustomProvider(fn (): EmbeddingsResponse => new EmbeddingsResponse([[0.25]], new Usage(1), new Meta));

        $this->assertSame([[0.25]], Embeddings::for(['hello'])->cache(0)->generate('cache-test')->embeddings);
    }

    /**
     * Register a contract-only provider to exercise cache behavior independently of a vendor gateway.
     */
    protected function useCustomProvider(Closure $generate): void
    {
        Ai::extend('cache-test', function (Application $app, array $config) use ($generate): EmbeddingProvider {
            $provider = Double::for(EmbeddingProvider::class)->strict();
            $provider->allows('name')->returns('cache-test');
            $provider->allows('driver')->returns('cache-test');
            $provider->allows('providerCredentials')->returns(['key' => $config['key']]);
            $provider->allows('additionalConfiguration')->returns(array_diff_key($config, array_flip(['name', 'driver', 'key'])));
            $provider->allows('defaultEmbeddingsModel')->returns('embedding-model');
            $provider->allows('resolveEmbeddingDimensions')->returns(1);
            $provider->allows('withHeaders');
            $provider->allows('embeddings')->resolves($generate);

            return $provider;
        });
    }
}

class EmbeddingsCacheProvider extends Provider implements EmbeddingProvider
{
    use GeneratesEmbeddings;
    use HasEmbeddingGateway;

    /**
     * Get the default embeddings model.
     */
    public function defaultEmbeddingsModel(): string
    {
        return 'embedding-model';
    }

    /**
     * Get the default embeddings dimensions.
     */
    public function defaultEmbeddingsDimensions(): int
    {
        return 1;
    }
}
