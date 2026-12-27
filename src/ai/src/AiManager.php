<?php

declare(strict_types=1);

namespace Hypervel\Ai;

use Closure;
use Hypervel\Ai\Concerns\InteractsWithFakeAgents;
use Hypervel\Ai\Concerns\InteractsWithFakeAudio;
use Hypervel\Ai\Concerns\InteractsWithFakeClassification;
use Hypervel\Ai\Concerns\InteractsWithFakeEmbeddings;
use Hypervel\Ai\Concerns\InteractsWithFakeFiles;
use Hypervel\Ai\Concerns\InteractsWithFakeImages;
use Hypervel\Ai\Concerns\InteractsWithFakeReranking;
use Hypervel\Ai\Concerns\InteractsWithFakeStores;
use Hypervel\Ai\Concerns\InteractsWithFakeTranscriptions;
use Hypervel\Ai\Contracts\Agent;
use Hypervel\Ai\Contracts\Providers\AudioProvider;
use Hypervel\Ai\Contracts\Providers\ClassificationProvider;
use Hypervel\Ai\Contracts\Providers\EmbeddingProvider;
use Hypervel\Ai\Contracts\Providers\FileProvider;
use Hypervel\Ai\Contracts\Providers\ImageProvider;
use Hypervel\Ai\Contracts\Providers\RerankingProvider;
use Hypervel\Ai\Contracts\Providers\StoreProvider;
use Hypervel\Ai\Contracts\Providers\TextProvider;
use Hypervel\Ai\Contracts\Providers\TranscriptionProvider;
use Hypervel\Ai\Enums\Lab;
use Hypervel\Ai\Gateway\Anthropic\AnthropicGateway;
use Hypervel\Ai\Gateway\Gemini\GeminiGateway;
use Hypervel\Ai\Gateway\OpenAi\OpenAiGateway;
use Hypervel\Ai\Integrations\Tenancy\TenancyIntegration;
use Hypervel\Ai\Providers\AnthropicProvider;
use Hypervel\Ai\Providers\AzureOpenAiProvider;
use Hypervel\Ai\Providers\BedrockProvider;
use Hypervel\Ai\Providers\CohereProvider;
use Hypervel\Ai\Providers\DeepSeekProvider;
use Hypervel\Ai\Providers\ElevenLabsProvider;
use Hypervel\Ai\Providers\GeminiProvider;
use Hypervel\Ai\Providers\GroqProvider;
use Hypervel\Ai\Providers\JinaProvider;
use Hypervel\Ai\Providers\LaravelCloudProvider;
use Hypervel\Ai\Providers\MistralProvider;
use Hypervel\Ai\Providers\OllamaProvider;
use Hypervel\Ai\Providers\OpenAiCompatibleProvider;
use Hypervel\Ai\Providers\OpenAiProvider;
use Hypervel\Ai\Providers\OpenResponsesProvider;
use Hypervel\Ai\Providers\OpenRouterProvider;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Ai\Providers\TypeSafeProvider;
use Hypervel\Ai\Providers\VoyageAiProvider;
use Hypervel\Ai\Providers\XaiProvider;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\MultipleInstanceManager;
use Hypervel\Tenancy\TenancyManager;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;

use function hash;
use function is_array;
use function is_string;
use function json_encode;
use function preg_match;
use function str_starts_with;

class AiManager extends MultipleInstanceManager
{
    use InteractsWithFakeAgents;
    use InteractsWithFakeAudio;
    use InteractsWithFakeClassification;
    use InteractsWithFakeEmbeddings;
    use InteractsWithFakeFiles;
    use InteractsWithFakeImages;
    use InteractsWithFakeReranking;
    use InteractsWithFakeStores;
    use InteractsWithFakeTranscriptions;

    public const string HTTP_CONNECTION = 'ai-providers';

    public const string ON_DEMAND_PROVIDERS_CONTEXT_KEY = '__ai.on_demand_providers';

    /** @var null|Closure(string, array<string, mixed>): array<string, mixed> */
    protected ?Closure $providerConfigResolver = null;

    protected ?string $conversationPartitionColumn = null;

    /** @var null|Closure(): (null|int|string) */
    protected ?Closure $conversationPartitionResolver = null;

    /** @var null|Closure(): ?string */
    protected ?Closure $embeddingsCacheScopeResolver = null;

    /** @var null|Closure(): ?Closure */
    protected ?Closure $contextCapture = null;

    protected ?TenancyIntegration $tenancy = null;

    /**
     * Create a new AI manager instance.
     */
    public function __construct(Application $app)
    {
        parent::__construct($app);

        if ($app->bound(TenancyManager::class)) {
            $app->make(TenancyIntegration::class)->configure($this);
        }
    }

    /**
     * Build an on-demand provider instance from the given configuration.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    public function build(#[SensitiveParameter] array $config): Provider
    {
        $name = $config['name'] ?? 'ondemand_' . hash('sha256', json_encode($config, JSON_THROW_ON_ERROR));

        if ($name === '') {
            throw new InvalidArgumentException('The provider name cannot be empty.');
        }

        if ($this->config->has("ai.providers.{$name}") || Lab::tryFrom($name) !== null) {
            throw new InvalidArgumentException("The provider name [{$name}] is already taken.");
        }

        $providers = CoroutineContext::get(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY, []);
        $providers[$name] = ['config' => [...$config, 'ondemand' => true]];
        CoroutineContext::set(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY, $providers);

        return $this->instance($name);
    }

    /**
     * Get a provider without retaining operation-owned credentials in the worker.
     */
    public function instance(Provider|string|null $name = null): mixed
    {
        if ($name instanceof Provider) {
            return $name;
        }

        $name = $name === null || $name === '' ? $this->getDefaultInstance() : $name;
        $providers = CoroutineContext::get(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY, []);

        if (isset($providers[$name])) {
            if (! isset($providers[$name]['instance'])) {
                $instance = $this->resolve($name);
                $providers = CoroutineContext::get(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY, []);
                $providers[$name]['instance'] = $instance;
                CoroutineContext::set(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY, $providers);
            }

            return $providers[$name]['instance'];
        }

        if ($this->providerConfigResolver !== null) {
            return $this->resolve($name);
        }

        return parent::instance($name);
    }

    /**
     * Get an on-demand provider from the current operation, if one exists.
     *
     * @internal
     */
    public function onDemandProvider(string $name): ?Provider
    {
        $providers = CoroutineContext::get(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY, []);

        if (! isset($providers[$name])) {
            return null;
        }

        return $providers[$name]['instance'] ?? $this->instance($name);
    }

    /**
     * Capture on-demand providers before an earlier failover attempt can replace them.
     *
     * @internal
     *
     * @param list<array{Provider|string, ?string}> $providers
     * @return non-empty-list<array{Provider|string, ?string}>
     *
     * @throws RuntimeException
     */
    public function resolveOnDemandProviders(array $providers): array
    {
        if ($providers === []) {
            throw new RuntimeException('No AI providers were configured.');
        }

        foreach ($providers as $index => [$provider, $model]) {
            if (is_string($provider)) {
                $providers[$index] = [$this->onDemandProvider($provider) ?? $provider, $model];
            }
        }

        return $providers;
    }

    /**
     * Forget resolved providers while retaining their configuration.
     *
     * Forgetting a configured provider affects every request on the worker;
     * on-demand providers belong to the current operation.
     */
    public function forgetInstance(array|string|null $name = null): static
    {
        $name ??= $this->getDefaultInstance();
        $providers = CoroutineContext::get(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY, []);

        foreach ((array) $name as $instanceName) {
            unset($providers[$instanceName]['instance']);
        }

        CoroutineContext::set(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY, $providers);

        return parent::forgetInstance($name);
    }

    /**
     * Remove a resolved provider.
     *
     * Forgetting a configured provider affects every request on the worker;
     * on-demand providers belong to the current operation.
     */
    public function purge(?string $name = null): void
    {
        $this->forgetInstance($name);
    }

    /**
     * Get an audio provider instance by name.
     *
     * @throws LogicException
     */
    public function audioProvider(Provider|string|null $name = null): AudioProvider
    {
        return $this->ensureProviderSupports(AudioProvider::class, 'audio generation', $name);
    }

    /**
     * Get an audio provider instance, using a fake gateway if audio is faked.
     *
     * @throws LogicException
     */
    public function fakeableAudioProvider(Provider|string|null $name = null): AudioProvider
    {
        $provider = $this->audioProvider($name);

        return $this->audioIsFaked()
            ? (clone $provider)->useAudioGateway($this->fakeAudioGateway())
            : $provider;
    }

    /**
     * Get a classification provider instance by name.
     *
     * @throws LogicException
     */
    public function classificationProvider(Provider|string|null $name = null): ClassificationProvider
    {
        return $this->ensureProviderSupports(ClassificationProvider::class, 'classification', $name);
    }

    /**
     * Get a classification provider instance, using a fake gateway if classification is faked.
     *
     * @throws LogicException
     */
    public function fakeableClassificationProvider(Provider|string|null $name = null): ClassificationProvider
    {
        $provider = $this->classificationProvider($name);

        return $this->classificationIsFaked()
            ? (clone $provider)->useClassificationGateway($this->fakeClassificationGateway())
            : $provider;
    }

    /**
     * Get an embedding provider instance by name.
     *
     * @throws LogicException
     */
    public function embeddingProvider(Provider|string|null $name = null): EmbeddingProvider
    {
        return $this->ensureProviderSupports(EmbeddingProvider::class, 'embedding generation', $name);
    }

    /**
     * Get an embedding provider instance, using a fake gateway if embeddings are faked.
     *
     * @throws LogicException
     */
    public function fakeableEmbeddingProvider(Provider|string|null $name = null): EmbeddingProvider
    {
        $provider = $this->embeddingProvider($name);

        return $this->embeddingsAreFaked()
            ? (clone $provider)->useEmbeddingGateway($this->fakeEmbeddingGateway())
            : $provider;
    }

    /**
     * Get a reranking provider instance by name.
     *
     * @throws LogicException
     */
    public function rerankingProvider(Provider|string|null $name = null): RerankingProvider
    {
        return $this->ensureProviderSupports(RerankingProvider::class, 'reranking', $name);
    }

    /**
     * Get a reranking provider instance, using a fake gateway if reranking is faked.
     *
     * @throws LogicException
     */
    public function fakeableRerankingProvider(Provider|string|null $name = null): RerankingProvider
    {
        $provider = $this->rerankingProvider($name);

        return $this->rerankingIsFaked()
            ? (clone $provider)->useRerankingGateway($this->fakeRerankingGateway())
            : $provider;
    }

    /**
     * Get an image provider instance by name.
     *
     * @throws LogicException
     */
    public function imageProvider(Provider|string|null $name = null): ImageProvider
    {
        return $this->ensureProviderSupports(ImageProvider::class, 'image generation', $name);
    }

    /**
     * Get an image provider instance, using a fake gateway if images are faked.
     *
     * @throws LogicException
     */
    public function fakeableImageProvider(Provider|string|null $name = null): ImageProvider
    {
        $provider = $this->imageProvider($name);

        return $this->imagesAreFaked()
            ? (clone $provider)->useImageGateway($this->fakeImageGateway())
            : $provider;
    }

    /**
     * Get a text provider instance by name.
     *
     * @throws LogicException
     */
    public function textProvider(Provider|string|null $name = null): TextProvider
    {
        return $this->ensureProviderSupports(TextProvider::class, 'text generation', $name);
    }

    /**
     * Get a provider instance for an agent by name.
     *
     * @throws LogicException
     */
    public function textProviderFor(Agent $agent, Provider|string|null $name = null): TextProvider
    {
        $provider = $this->textProvider($name);

        return $this->hasFakeGatewayFor($agent)
            ? (clone $provider)->useTextGateway($this->fakeGatewayFor($agent))
            : $provider;
    }

    /**
     * Get a transcription provider instance by name.
     *
     * @throws LogicException
     */
    public function transcriptionProvider(Provider|string|null $name = null): TranscriptionProvider
    {
        return $this->ensureProviderSupports(TranscriptionProvider::class, 'transcription generation', $name);
    }

    /**
     * Get a transcription provider instance, using a fake gateway if transcriptions are faked.
     *
     * @throws LogicException
     */
    public function fakeableTranscriptionProvider(Provider|string|null $name = null): TranscriptionProvider
    {
        $provider = $this->transcriptionProvider($name);

        return $this->transcriptionsAreFaked()
            ? (clone $provider)->useTranscriptionGateway($this->fakeTranscriptionGateway())
            : $provider;
    }

    /**
     * Get a file provider instance by name.
     *
     * @throws LogicException
     */
    public function fileProvider(Provider|string|null $name = null): FileProvider
    {
        return $this->ensureProviderSupports(FileProvider::class, 'file management', $name);
    }

    /**
     * Get a file provider instance, using a fake gateway if files are faked.
     *
     * @throws LogicException
     */
    public function fakeableFileProvider(Provider|string|null $name = null): FileProvider
    {
        $provider = $this->fileProvider($name);

        return $this->filesAreFaked()
            ? (clone $provider)->useFileGateway($this->fakeFileGateway())
            : $provider;
    }

    /**
     * Get a store provider instance by name.
     *
     * @throws LogicException
     */
    public function storeProvider(Provider|string|null $name = null): StoreProvider
    {
        return $this->ensureProviderSupports(StoreProvider::class, 'store management', $name);
    }

    /**
     * Get a store provider instance, using a fake gateway if stores are faked.
     *
     * @throws LogicException
     */
    public function fakeableStoreProvider(Provider|string|null $name = null): StoreProvider
    {
        $provider = $this->storeProvider($name);

        return $this->storesAreFaked()
            ? (clone $provider)->useStoreGateway($this->fakeStoreGateway())
            : $provider;
    }

    protected function createDriver(string $driver, #[SensitiveParameter] array $config): Provider
    {
        return match (Lab::tryFrom($driver)) {
            Lab::Anthropic => $this->createAnthropicDriver($config),
            Lab::Azure => $this->createAzureDriver($config),
            Lab::Bedrock => $this->createBedrockDriver($config),
            Lab::Cohere => $this->createCohereDriver($config),
            Lab::DeepSeek => $this->createDeepseekDriver($config),
            Lab::ElevenLabs => $this->createElevenDriver($config),
            Lab::Gemini => $this->createGeminiDriver($config),
            Lab::Groq => $this->createGroqDriver($config),
            Lab::Jina => $this->createJinaDriver($config),
            Lab::LaravelCloud => $this->createLaravelCloudDriver($config),
            Lab::Mistral => $this->createMistralDriver($config),
            Lab::Ollama => $this->createOllamaDriver($config),
            Lab::OpenAI => $this->createOpenaiDriver($config),
            Lab::OpenAICompatible => $this->createOpenaiCompatibleDriver($config),
            Lab::OpenResponses => $this->createOpenResponsesDriver($config),
            Lab::OpenRouter => $this->createOpenrouterDriver($config),
            Lab::TypeSafe => $this->createTypesafeDriver($config),
            Lab::VoyageAI => $this->createVoyageaiDriver($config),
            Lab::xAI => $this->createXaiDriver($config),
            null => throw new InvalidArgumentException("AI driver [{$driver}] is not supported. Use a Lab value or register a custom driver."),
        };
    }

    /**
     * Create an Anthropic powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createAnthropicDriver(#[SensitiveParameter] array $config): AnthropicProvider
    {
        return new AnthropicProvider(
            new AnthropicGateway($this->app->make(Dispatcher::class)),
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create an Azure OpenAI powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createAzureDriver(#[SensitiveParameter] array $config): AzureOpenAiProvider
    {
        return new AzureOpenAiProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create an AWS Bedrock powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createBedrockDriver(#[SensitiveParameter] array $config): BedrockProvider
    {
        return new BedrockProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create a Cohere powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createCohereDriver(#[SensitiveParameter] array $config): CohereProvider
    {
        return new CohereProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create a DeepSeek powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createDeepseekDriver(#[SensitiveParameter] array $config): DeepSeekProvider
    {
        return new DeepSeekProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create an ElevenLabs powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createElevenDriver(#[SensitiveParameter] array $config): ElevenLabsProvider
    {
        return new ElevenLabsProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create a Gemini powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createGeminiDriver(#[SensitiveParameter] array $config): GeminiProvider
    {
        return new GeminiProvider(
            new GeminiGateway($this->app->make(Dispatcher::class)),
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create a Groq powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createGroqDriver(#[SensitiveParameter] array $config): GroqProvider
    {
        return new GroqProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create a Jina powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createJinaDriver(#[SensitiveParameter] array $config): JinaProvider
    {
        return new JinaProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create a Mistral AI powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createMistralDriver(#[SensitiveParameter] array $config): MistralProvider
    {
        return new MistralProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create a Laravel Cloud AI gateway powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createLaravelCloudDriver(#[SensitiveParameter] array $config): LaravelCloudProvider
    {
        return new LaravelCloudProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create an Ollama powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createOllamaDriver(#[SensitiveParameter] array $config): OllamaProvider
    {
        return new OllamaProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create an OpenAI powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createOpenaiDriver(#[SensitiveParameter] array $config): OpenAiProvider
    {
        return new OpenAiProvider(
            new OpenAiGateway($this->app->make(Dispatcher::class)),
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create an OpenAI-compatible powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createOpenaiCompatibleDriver(#[SensitiveParameter] array $config): OpenAiCompatibleProvider
    {
        return new OpenAiCompatibleProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create an Open Responses powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createOpenResponsesDriver(#[SensitiveParameter] array $config): OpenResponsesProvider
    {
        return new OpenResponsesProvider($config, $this->app->make(Dispatcher::class));
    }

    /**
     * Create an OpenRouter powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createOpenrouterDriver(#[SensitiveParameter] array $config): OpenRouterProvider
    {
        return new OpenRouterProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create a TypeSafe powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createTypesafeDriver(#[SensitiveParameter] array $config): TypeSafeProvider
    {
        return new TypeSafeProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create a VoyageAI powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createVoyageaiDriver(#[SensitiveParameter] array $config): VoyageAiProvider
    {
        return new VoyageAiProvider(
            $config,
            $this->app->make(Dispatcher::class)
        );
    }

    /**
     * Create an xAI powered instance.
     *
     * @param array<string, mixed> $config
     */
    public function createXaiDriver(#[SensitiveParameter] array $config): XaiProvider
    {
        return new XaiProvider(
            $config,
            $this->app->make(Dispatcher::class),
        );
    }

    /**
     * Get a provider instance by name, ensuring it implements the given capability contract.
     *
     * @template TProvider
     *
     * @param class-string<TProvider> $contract
     * @return TProvider
     *
     * @throws LogicException
     */
    protected function ensureProviderSupports(string $contract, string $capability, Provider|string|null $name): mixed
    {
        $instance = $this->instance($name);

        if (! $instance instanceof $contract) {
            throw new LogicException('Provider [' . $instance::class . "] does not support {$capability}.");
        }

        return $instance;
    }

    /**
     * Get the default instance name.
     */
    public function getDefaultInstance(): string
    {
        // @phpstan-ignore hypervel.untypedConfigRead (The default provider may be a provider name or a Lab enum.)
        $default = $this->config->get('ai.default');

        if ($default instanceof Lab) {
            return $default->value;
        }

        if (is_array($default)) {
            throw new InvalidArgumentException('The "ai.default" config value must be a string provider name or a Lab enum, not an array.');
        }

        return $default;
    }

    /**
     * Set the default instance name.
     *
     * This changes the worker's default provider for every request.
     */
    #[BootOnly]
    public function setDefaultInstance(string $name): void
    {
        $this->config->set('ai.default', $name);
    }

    /**
     * Get the instance specific configuration.
     */
    public function getInstanceConfig(string $name): array
    {
        $providers = CoroutineContext::get(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY, []);
        $config = $providers[$name]['config'] ?? $this->config->nullableArray('ai.providers.' . $name, null);

        if ($config === null && str_starts_with($name, 'ondemand_')) {
            throw new InvalidArgumentException("On-demand provider [{$name}] was not built in this operation. Build it where the work runs, such as the agent's provider() method.");
        }

        $config ??= ['driver' => $name];

        if (! isset($providers[$name]) && $this->providerConfigResolver !== null) {
            $config = ($this->providerConfigResolver)($name, $config);
        }

        if ($config['driver'] instanceof Lab) {
            $config['driver'] = $config['driver']->value;
        }

        $config['name'] = $name;

        return $config;
    }

    /**
     * Configure the provider configuration resolver.
     *
     * Configured providers are rebuilt on every lookup, including those built
     * by custom creators. Keep custom creators inexpensive and stateless.
     *
     * On the shared manager, the callback applies to every later AI operation.
     *
     * @param Closure(string, array<string, mixed>): array<string, mixed> $resolver
     */
    #[BootOnly(whenShared: true)]
    public function resolveProviderConfigUsing(Closure $resolver): void
    {
        if ($this->providerConfigResolver !== null) {
            throw new LogicException('The AI provider configuration resolver is already registered.');
        }

        $this->providerConfigResolver = $resolver;
    }

    /**
     * Configure the conversation row partition resolver.
     *
     * On the shared manager, the column and callback apply to every subsequent
     * conversation operation.
     *
     * @param Closure(): (null|int|string) $resolver
     */
    #[BootOnly(whenShared: true)]
    public function resolveConversationPartitionUsing(string $column, Closure $resolver): void
    {
        if ($this->conversationPartitionResolver !== null) {
            throw new LogicException('The AI conversation partition resolver is already registered.');
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) !== 1) {
            throw new InvalidArgumentException('The AI conversation partition column must be a simple SQL identifier.');
        }

        $this->conversationPartitionColumn = $column;
        $this->conversationPartitionResolver = $resolver;
    }

    /**
     * Get the configured conversation partition column.
     */
    public function conversationPartitionColumn(): ?string
    {
        return $this->conversationPartitionColumn;
    }

    /**
     * Resolve the current conversation partition.
     */
    public function conversationPartition(): int|string|null
    {
        if ($this->conversationPartitionResolver === null) {
            return null;
        }

        $partition = ($this->conversationPartitionResolver)();

        if ($partition === null || $partition === '') {
            throw new LogicException('The AI conversation partition could not be resolved.');
        }

        return $partition;
    }

    /**
     * Configure the embeddings cache scope resolver.
     *
     * On the shared manager, the callback applies to every subsequent
     * embeddings cache operation.
     *
     * @param Closure(): ?string $resolver
     */
    #[BootOnly(whenShared: true)]
    public function resolveEmbeddingsCacheScopeUsing(Closure $resolver): void
    {
        if ($this->embeddingsCacheScopeResolver !== null) {
            throw new LogicException('The AI embeddings cache scope resolver is already registered.');
        }

        $this->embeddingsCacheScopeResolver = $resolver;
    }

    /**
     * Resolve the current embeddings cache scope.
     */
    public function embeddingsCacheScope(): ?string
    {
        $scope = $this->embeddingsCacheScopeResolver === null ? null : ($this->embeddingsCacheScopeResolver)();

        if ($scope === '') {
            throw new LogicException('The AI embeddings cache scope must not be empty.');
        }

        return $scope;
    }

    /**
     * Configure context capture for deferred operations.
     *
     * The returned runner wraps every stream resumption and AI callback,
     * including nested failover and sub-agent streams. It must be safe to nest
     * and inexpensive to re-enter when its context is already active. Return
     * a runner for a captured empty context too; null means no wrapper.
     *
     * On the shared manager, the callback applies to every later AI operation.
     *
     * @param Closure(): ?Closure $capture
     */
    #[BootOnly(whenShared: true)]
    public function captureContextUsing(Closure $capture): void
    {
        if ($this->contextCapture !== null) {
            throw new LogicException('The AI context capture callback is already registered.');
        }

        $this->contextCapture = $capture;
    }

    /**
     * Capture a runner for the current operation's context.
     *
     * @return null|Closure(Closure): mixed
     */
    public function captureContext(): ?Closure
    {
        $tenantRunner = $this->tenancy?->captureContext();
        $appRunner = $this->contextCapture === null ? null : ($this->contextCapture)();

        if ($tenantRunner === null) {
            return $appRunner;
        }

        if ($appRunner === null) {
            return $tenantRunner;
        }

        return static fn (Closure $callback): mixed => $tenantRunner(
            static fn (): mixed => $appRunner($callback),
        );
    }

    /**
     * Register the tenancy integration adapter on this manager.
     *
     * On the shared manager, the adapter applies to every subsequent AI operation.
     *
     * @internal
     */
    #[BootOnly(whenShared: true)]
    public function useTenancyIntegration(TenancyIntegration $tenancy): void
    {
        $this->tenancy = $tenancy;
    }

    /**
     * Determine whether the tenancy integration adapter is attached.
     *
     * @internal
     */
    public function usesTenancyIntegration(): bool
    {
        return $this->tenancy !== null;
    }

    /**
     * Resolve the tenancy-contributed embeddings cache scope.
     *
     * @internal
     */
    public function tenantEmbeddingsCacheScope(): ?string
    {
        return $this->tenancy?->embeddingsCacheScope();
    }

    /**
     * Guard a conversation write against the active tenancy context and lifecycle.
     *
     * @internal
     */
    public function ensureConversationWriteAllowed(string $target): void
    {
        $this->tenancy?->ensureWriteAllowed($target);
    }

    /**
     * Flush the on-demand providers built during the current operation.
     */
    public function flushState(): void
    {
        CoroutineContext::forget(self::ON_DEMAND_PROVIDERS_CONTEXT_KEY);
    }
}
