<?php

declare(strict_types=1);

namespace Hypervel\Socialite;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Hypervel\Contracts\Telescope\TelescopeTag;
use Hypervel\Http\Client\Guzzle\ReleaseIdleDatabaseConnections;
use Hypervel\Http\Request;
use Hypervel\Socialite\Concerns\HasProviderContext;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Str;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

use function array_replace;

abstract class AbstractProvider
{
    use HasProviderContext;

    /**
     * The custom parameters to be sent with the request.
     *
     * @var array<string, mixed>
     */
    protected array $parameters = [];

    /**
     * Indicates if the session state should be utilized.
     */
    protected bool $stateless = false;

    /**
     * The provider's baseline configuration.
     *
     * Seeded once at registration/build time via withConfig(). Persists for the
     * worker lifetime as the fallback for getConfig() when no per-request
     * override exists in coroutine context.
     *
     * @var array<array-key, mixed>
     */
    protected array $additionalConfig = [];

    /**
     * Create a new provider instance.
     *
     * @param array<string, mixed> $guzzle
     */
    public function __construct(Request $request, protected array $guzzle = [])
    {
        $this->setRequest($request);
    }

    /**
     * Set the baseline provider configuration.
     *
     * On a worker-cached provider, the configuration persists and affects every
     * subsequent request. Use setConfig() for per-request overrides.
     *
     * @param array<array-key, mixed> $config
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function withConfig(#[SensitiveParameter] array $config): static
    {
        $this->additionalConfig = $config;

        return $this;
    }

    /**
     * Override provider configuration for the current request.
     *
     * The override is isolated to the current coroutine and must be applied
     * independently on the redirect and callback requests.
     *
     * @param array<array-key, mixed> $config
     * @return $this
     */
    public function setConfig(#[SensitiveParameter] array $config): static
    {
        $this->setContext('additionalConfig', array_replace($this->getConfig(), $config));

        return $this;
    }

    /**
     * Get a value from the provider configuration.
     *
     * Reads per-request context first, falls back to baseline instance property.
     *
     * @return ($key is null ? array<array-key, mixed> : mixed)
     */
    protected function getConfig(?string $key = null, mixed $default = null): mixed
    {
        $config = $this->getContext('additionalConfig', $this->additionalConfig);

        return Arr::get($config, $key, $default);
    }

    /**
     * Get an instance of the Guzzle HTTP client.
     */
    protected function getHttpClient(): Client
    {
        return $this->getOrSetContext('httpClient', function () {
            $client = new Client([
                ...$this->guzzle,
                'telescope_tags' => [TelescopeTag::Socialite, ...($this->guzzle['telescope_tags'] ?? [])],
            ]);

            if (! isset($this->guzzle['handler'])) {
                // Guzzle applies client-level connection options only to the default handler it builds.
                /** @var HandlerStack<callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed>> $handler */
                $handler = $client->getConfig('handler');
                $handler->push(new ReleaseIdleDatabaseConnections, 'release_idle_database_connections');
            }

            return $client;
        });
    }

    /**
     * Set the Guzzle HTTP client instance.
     *
     * @return $this
     */
    public function setHttpClient(Client $client): static
    {
        $this->setContext('httpClient', $client);

        return $this;
    }

    /**
     * Set the request instance.
     *
     * Stores the request in coroutine context so cached providers read the
     * current request without leaking it to concurrent coroutines.
     *
     * @return $this
     */
    public function setRequest(Request $request): static
    {
        $this->setContext('request', $request);

        return $this;
    }

    /**
     * Get the request instance.
     */
    protected function getRequest(): Request
    {
        $request = $this->getContext('request');

        if (! $request instanceof Request) {
            throw new LogicException(
                'No request is available for this provider. Resolve it through Socialite::driver() or call setRequest().'
            );
        }

        return $request;
    }

    /**
     * Determine if the provider is operating with state.
     */
    protected function usesState(): bool
    {
        return ! $this->isStateless();
    }

    /**
     * Determine if the provider is operating as stateless.
     */
    protected function isStateless(): bool
    {
        return $this->getContext('stateless', $this->stateless);
    }

    /**
     * Indicate that the provider should operate as stateless.
     *
     * @return $this
     */
    public function stateless(): static
    {
        $this->setContext('stateless', true);

        return $this;
    }

    /**
     * Get the string used for session state.
     */
    protected function getState(): string
    {
        return Str::random(40);
    }

    /**
     * Set the custom parameters of the request.
     *
     * @param array<string, mixed> $parameters
     * @return $this
     */
    public function with(array $parameters): static
    {
        $this->setContext('parameters', $parameters);

        return $this;
    }

    /**
     * Get the custom parameters of the request.
     *
     * @return array<string, mixed>
     */
    protected function getParameters(): array
    {
        return $this->getContext('parameters', $this->parameters);
    }
}
