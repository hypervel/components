<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\OpenAi\Concerns;

use Hypervel\Ai\Exceptions\AiException;
use Hypervel\Ai\Gateway\Concerns\CreatesClient;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Http\Client\PendingRequest;

use function rtrim;

trait CreatesOpenAiClient
{
    use CreatesClient;

    /**
     * Get an HTTP client for the OpenAI API.
     *
     * @return PendingRequest<false>
     */
    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        return $this->createClient(
            $this->baseUrl($provider),
            ['Authorization' => 'Bearer ' . $provider->providerCredentials()['key']],
            $provider->additionalConfiguration()['headers'] ?? [],
            $timeout ?? 60,
        )->connection($this->httpConnection($provider));
    }

    private function deleteResource(Provider $provider, string $path): void
    {
        $response = $this->withErrorHandling(
            $provider->name(),
            fn () => $this->client($provider)->delete($path)->throwUnlessStatus(200),
        );

        if ($response->json('deleted') !== true) {
            throw new AiException("Provider [{$provider->name()}] did not confirm deletion.");
        }
    }

    /**
     * Get the base URL for the OpenAI-compatible API.
     */
    protected function baseUrl(Provider $provider): string
    {
        return rtrim($provider->additionalConfiguration()['url'] ?? 'https://api.openai.com/v1', '/');
    }
}
