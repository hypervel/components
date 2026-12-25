<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\OpenResponses\Concerns;

use Hypervel\Ai\Gateway\Concerns\CreatesClient;
use Hypervel\Ai\Providers\Provider;
use Hypervel\Http\Client\PendingRequest;
use InvalidArgumentException;

use function rtrim;

trait CreatesOpenResponsesClient
{
    use CreatesClient;

    /**
     * Get an HTTP client for the Open Responses API.
     *
     * @return PendingRequest<false>
     */
    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        $key = $provider->providerCredentials()['key'] ?? null;

        return $this->createClient(
            $this->baseUrl($provider),
            filled($key) ? ['Authorization' => 'Bearer ' . $key] : [],
            $provider->additionalConfiguration()['headers'] ?? [],
            $timeout ?? 60,
        )->connection($this->httpConnection($provider));
    }

    /**
     * Get the base URL for the Open Responses API.
     */
    protected function baseUrl(Provider $provider): string
    {
        $url = $provider->additionalConfiguration()['url'] ?? null;

        if (blank($url)) {
            throw new InvalidArgumentException(
                "The [{$provider->name()}] open-responses provider requires a 'url' to be configured."
            );
        }

        return rtrim((string) $url, '/');
    }
}
