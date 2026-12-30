<?php

declare(strict_types=1);

namespace Hypervel\Ai\PendingResponses;

use Hypervel\Ai\Ai;
use Hypervel\Ai\AiManager;
use Hypervel\Ai\Contracts\Files\HasProviderId;
use Hypervel\Ai\Contracts\Files\StorableFile;
use Hypervel\Ai\Contracts\Providers\EmbeddingProvider;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Events\ProviderFailedOver;
use Hypervel\Ai\Exceptions\EmbeddingsCountMismatchException;
use Hypervel\Ai\Exceptions\FailoverableException;
use Hypervel\Ai\Files\Audio;
use Hypervel\Ai\Files\Document;
use Hypervel\Ai\Files\Image;
use Hypervel\Ai\Files\RemoteAudio;
use Hypervel\Ai\Files\RemoteDocument;
use Hypervel\Ai\Files\RemoteImage;
use Hypervel\Ai\Files\RemoteVideo;
use Hypervel\Ai\Files\Video;
use Hypervel\Ai\Jobs\GenerateEmbeddings;
use Hypervel\Ai\PendingResponses\Concerns\ResolvesProviderOptions;
use Hypervel\Ai\Prompts\QueuedEmbeddingsPrompt;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\Usage;
use Hypervel\Ai\Responses\EmbeddingsResponse;
use Hypervel\Ai\Responses\QueuedEmbeddingsResponse;
use Hypervel\Container\Container;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Config;
use Hypervel\Support\Facades\Event;
use Hypervel\Support\Traits\Conditionable;
use InvalidArgumentException;

use function array_combine;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function get_debug_type;
use function hash;
use function is_array;
use function is_null;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;

class PendingEmbeddingsGeneration
{
    use Conditionable;
    use ResolvesProviderOptions;

    public const int DEFAULT_CACHE_SECONDS = 60 * 60 * 24 * 30;

    protected ?int $dimensions = null;

    protected ?int $cacheSeconds = null;

    protected ?bool $shouldCache = null;

    protected ?bool $cacheIndividually = null;

    protected bool $cacheAcrossTenants = false;

    protected int $timeout = 30;

    /**
     * Create a new pending embeddings generation instance.
     *
     * @param array<int, Audio|Document|Image|string|Video> $inputs
     *
     * @throws InvalidArgumentException
     */
    public function __construct(protected array $inputs)
    {
        if (! array_is_list($inputs)) {
            throw new InvalidArgumentException('Inputs to embed must be a list, not an associative array.');
        }

        if (blank($inputs)) {
            throw new InvalidArgumentException('At least one input is required to generate embeddings.');
        }

        foreach ($inputs as $index => $input) {
            if (is_string($input)) {
                if (blank($input)) {
                    throw new InvalidArgumentException("The input at index {$index} must be a non-blank string.");
                }

                continue;
            }

            if (! $input instanceof Image
                && ! $input instanceof Audio
                && ! $input instanceof Document
                && ! $input instanceof Video) {
                throw new InvalidArgumentException("The input at index {$index} must be a string or an image, audio, document, or video file.");
            }
        }
    }

    /**
     * Specify the dimensions for the embeddings.
     */
    public function dimensions(int $dimensions): self
    {
        if ($dimensions <= 0) {
            throw new InvalidArgumentException('Embedding dimensions must be positive. Omit dimensions to use the provider default.');
        }

        $this->dimensions = $dimensions;

        return $this;
    }

    /**
     * Enable or disable caching for this embedding request.
     */
    public function cache(?int $seconds = null, ?bool $individually = null): self
    {
        if (! is_null($seconds) && $seconds <= 0) {
            $this->shouldCache = false;
            $this->cacheSeconds = null;
            $this->cacheIndividually = null;

            return $this;
        }

        $this->shouldCache = true;
        $this->cacheSeconds = $seconds ?? $this->cacheSeconds;
        $this->cacheIndividually = $individually ?? $this->cacheIndividually;

        return $this;
    }

    /**
     * Share cached embeddings across tenants while keeping any application cache scope.
     */
    public function cacheAcrossTenants(bool $share = true): self
    {
        $this->cacheAcrossTenants = $share;

        return $this;
    }

    /**
     * Specify the timeout (in seconds) for the embeddings generation.
     */
    public function timeout(int $seconds = 30): self
    {
        $this->timeout = $seconds;

        return $this;
    }

    /**
     * Generate the embeddings.
     *
     * @param null|array<array-key, null|Lab|Provider|string>|Lab|Provider|string $provider
     *
     * @throws FailoverableException if every configured provider fails to generate the embeddings
     */
    public function generate(Provider|Lab|array|string|null $provider = null, ?string $model = null): EmbeddingsResponse
    {
        $providers = Ai::resolveOnDemandProviders(Provider::providerAndModelPairs(
            // @phpstan-ignore hypervel.untypedConfigRead (Providers may be selected by name, enum, or a failover list.)
            $provider ?? Config::get('ai.default_for_embeddings'),
            $model
        ));

        $seconds = $this->cacheLifetime();
        $lastException = null;

        foreach ($providers as [$provider, $model]) {
            $provider = Ai::fakeableEmbeddingProvider($provider);

            $model ??= $provider->defaultEmbeddingsModel();

            $dimensions = $seconds === null ? $this->dimensions : $provider->resolveEmbeddingDimensions($model, $this->dimensions);

            [$providerOptions, $headers] = $this->resolveProviderOptionsAndHeaders($provider);

            // Per-request headers stay outside the configured account identity.
            $identity = $seconds === null ? null : $this->cacheIdentity($provider, $model, $dimensions, $providerOptions);
            $provider = $provider->withHeaders($headers);

            try {
                if ($seconds === null) {
                    return $provider->embeddings($this->inputs, $dimensions, $model, $this->timeout, $providerOptions);
                }

                // Late chunking embeds the entire document, including repeated chunks.
                return ! ($providerOptions['late_chunking'] ?? false) && $this->shouldCacheIndividually()
                    ? $this->generateWithIndividualCaching($provider, $model, $dimensions, $providerOptions, $identity, $seconds)
                    : $this->generateWithSharedCaching($provider, $model, $dimensions, $providerOptions, $identity, $seconds);
            } catch (FailoverableException $e) {
                $lastException = $e;

                if (Event::hasListeners(ProviderFailedOver::class)) {
                    Event::dispatch(new ProviderFailedOver($provider, $model, $e));
                }
            }
        }

        throw $lastException;
    }

    /**
     * Generate the embeddings, caching the entire response under a single shared key.
     *
     * @param array<string, mixed> $providerOptions
     * @param array{prefix: string, fingerprint: string} $identity
     */
    protected function generateWithSharedCaching(EmbeddingProvider $provider, string $model, ?int $dimensions, array $providerOptions, array $identity, int $seconds): EmbeddingsResponse
    {
        $key = $this->cacheKey($identity);
        $cache = $this->cacheStore();
        $cached = $cache->get($key);

        if ($cached !== null) {
            $response = json_decode((string) $cached, true);

            return new EmbeddingsResponse($response['embeddings'], new Usage, new Meta(
                provider: $response['meta']['provider'],
                model: $response['meta']['model'],
            ));
        }

        $response = $this->generateForCache($provider, $this->inputs, $model, $dimensions, $providerOptions);
        $cache->tryPut($key, json_encode($response, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $seconds);

        return $response;
    }

    /**
     * Generate the embeddings, caching each input's embedding individually.
     *
     * @param array<string, mixed> $providerOptions
     * @param array{prefix: string, fingerprint: string} $identity
     *
     * @throws EmbeddingsCountMismatchException if the provider returns an embedding count that does not match the input count
     */
    protected function generateWithIndividualCaching(EmbeddingProvider $provider, string $model, ?int $dimensions, array $providerOptions, array $identity, int $seconds): EmbeddingsResponse
    {
        $keys = [];
        $missing = [];
        foreach ($this->inputs as $input) {
            $key = $this->individualCacheKey($identity, $input);
            $keys[] = $key;
            $missing[$key] = $input;
        }

        $cache = $this->cacheStore();
        $embeddings = [];
        foreach ($cache->getMany(array_keys($missing)) as $key => $value) {
            if ($value !== null) {
                $embeddings[$key] = json_decode((string) $value, true);
                unset($missing[$key]);
            }
        }

        $response = null;
        if ($missing !== []) {
            $response = $this->generateForCache($provider, array_values($missing), $model, $dimensions, $providerOptions);

            $values = [];
            foreach (array_combine(array_keys($missing), $response->embeddings) as $key => $embedding) {
                $embeddings[$key] = $embedding;
                $values[$key] = json_encode($embedding, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            }

            $cache->tryPutMany($values, $seconds);
        }

        $ordered = [];
        foreach ($keys as $key) {
            $ordered[] = $embeddings[$key];
        }

        return (new EmbeddingsResponse(
            $ordered,
            $response->usage ?? new Usage,
            $response->meta ?? new Meta(provider: $provider->name(), model: $model),
        ))->withRawResponse($response?->raw);
    }

    /**
     * @param array<int, Audio|Document|Image|string|Video> $inputs
     * @param array<string, mixed> $providerOptions
     * @throws EmbeddingsCountMismatchException
     */
    private function generateForCache(EmbeddingProvider $provider, array $inputs, string $model, ?int $dimensions, array $providerOptions): EmbeddingsResponse
    {
        $response = $provider->embeddings($inputs, $dimensions, $model, $this->timeout, $providerOptions);

        if (count($response->embeddings) !== count($inputs)) {
            throw new EmbeddingsCountMismatchException(count($inputs), count($response->embeddings));
        }

        return $response;
    }

    /**
     * Resolve the scope and effective provider identity for a cached attempt.
     *
     * @param array<string, mixed> $providerOptions
     * @return array{prefix: string, fingerprint: string}
     */
    protected function cacheIdentity(EmbeddingProvider $provider, string $model, ?int $dimensions, array $providerOptions): array
    {
        $manager = Container::getInstance()->make(AiManager::class);
        $scope = $manager->embeddingsCacheScope();
        $tenantScope = $this->cacheAcrossTenants ? null : $manager->tenantEmbeddingsCacheScope();

        $identity = [
            'name' => $provider->name(),
            'driver' => $provider->driver(),
            'credentials' => $provider->providerCredentials(),
            'configuration' => $provider->additionalConfiguration(),
            'model' => $model,
            'dimensions' => $dimensions,
            'options' => $this->fingerprintProviderOptions($providerOptions),
        ];

        if ($tenantScope !== null) {
            $identity['tenant'] = $tenantScope;
        }

        return [
            'prefix' => ($scope === null ? '' : $scope . ':') . 'hypervel-embeddings:v1:',
            'fingerprint' => hash('sha256', json_encode($this->normalizeForFingerprint($identity), JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Get the shared cache key for the entire embeddings request.
     *
     * @param array{prefix: string, fingerprint: string} $identity
     */
    protected function cacheKey(array $identity): string
    {
        return $identity['prefix'] . hash('sha256', json_encode([
            'identity' => $identity['fingerprint'],
            'inputs' => array_map($this->normalizeInputForCache(...), $this->inputs),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Get the cache key for an individual embeddings input.
     *
     * @param array{prefix: string, fingerprint: string} $identity
     */
    protected function individualCacheKey(array $identity, mixed $input): string
    {
        return $identity['prefix'] . hash('sha256', json_encode([
            'identity' => $identity['fingerprint'],
            'input' => $this->normalizeInputForCache($input),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Fingerprint the normalized provider options.
     *
     * @param array<string, mixed> $providerOptions
     */
    protected function fingerprintProviderOptions(array $providerOptions): string
    {
        if ($providerOptions === []) {
            return '';
        }

        $normalized = $this->normalizeForFingerprint($providerOptions);

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    /**
     * Recursively sort associative keys so the fingerprint is insensitive to key order.
     */
    protected function normalizeForFingerprint(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map($this->normalizeForFingerprint(...), $value);
        }

        ksort($value);

        return array_map($this->normalizeForFingerprint(...), $value);
    }

    /**
     * Normalize an embeddings input into a deterministic cache representation.
     *
     * @return array<string, null|string>
     */
    protected function normalizeInputForCache(mixed $input): array
    {
        if (is_string($input)) {
            return [
                'type' => 'text',
                'value' => $input,
            ];
        }

        $type = match (true) {
            $input instanceof Image => 'image',
            $input instanceof Audio => 'audio',
            $input instanceof Document => 'document',
            $input instanceof Video => 'video',
            default => throw new InvalidArgumentException('Unsupported embeddings input type [' . get_debug_type($input) . ']'),
        };

        return match (true) {
            $input instanceof HasProviderId => [
                'type' => $type,
                'source' => 'provider',
                'id' => $input->id(),
                'name' => $input->name(),
            ],
            $input instanceof RemoteImage,
            $input instanceof RemoteAudio,
            $input instanceof RemoteDocument,
            $input instanceof RemoteVideo => [
                'type' => $type,
                'source' => 'remote',
                'url' => $input->url,
                'mime' => $input->declaredMimeType(),
                'name' => $input->name(),
            ],
            $input instanceof StorableFile => [
                'type' => $type,
                'source' => 'content',
                'hash' => hash('sha256', $input->content()),
                'mime' => $input->mimeType(),
                'name' => $input->name(),
            ],
            default => throw new InvalidArgumentException('Unsupported embeddings input type [' . get_debug_type($input) . ']'),
        };
    }

    /**
     * Queue the generation of the embeddings.
     *
     * @param null|array<array-key, null|Lab|Provider|string>|Lab|Provider|string $provider
     */
    public function queue(Provider|Lab|array|string|null $provider = null, ?string $model = null): QueuedEmbeddingsResponse
    {
        if (Ai::embeddingsAreFaked()) {
            Ai::recordEmbeddingsGeneration(
                new QueuedEmbeddingsPrompt(
                    $this->inputs,
                    $this->dimensions,
                    $provider,
                    $model,
                    $this->timeout,
                    $this->queuedProviderOptions(),
                )
            );
        }

        return new QueuedEmbeddingsResponse(
            GenerateEmbeddings::dispatch($this, $provider, $model),
        );
    }

    /**
     * Get the cache store for embeddings.
     */
    protected function cacheStore(): CacheRepository
    {
        return Cache::store(config()->nullableString('ai.caching.embeddings.store', null));
    }

    private function cacheLifetime(): ?int
    {
        if (! ($this->shouldCache ?? Config::boolean('ai.caching.embeddings.cache', false))) {
            return null;
        }

        $seconds = $this->cacheSeconds ?? Config::integer('ai.caching.embeddings.seconds', self::DEFAULT_CACHE_SECONDS);

        if ($seconds <= 0) {
            throw new InvalidArgumentException('ai.caching.embeddings.seconds must be positive.');
        }

        return $seconds;
    }

    /**
     * Determine if embeddings should be cached individually per input.
     */
    protected function shouldCacheIndividually(): bool
    {
        return $this->cacheIndividually
            ?? Config::boolean('ai.caching.embeddings.individually', true);
    }
}
