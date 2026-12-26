<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Concerns;

use Hypervel\Ai\AiManager;
use Hypervel\Ai\Contracts\Providers\Provider;
use Hypervel\Contracts\Telescope\TelescopeTag;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Support\Facades\Http;
use SensitiveParameter;

use function strtolower;

trait CreatesClient
{
    /**
     * Create an HTTP client with the provider's request options.
     *
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $configuredHeaders
     * @return PendingRequest<false>
     */
    protected function createClient(
        string $baseUrl,
        #[SensitiveParameter]
        array $headers = [],
        #[SensitiveParameter]
        array $configuredHeaders = [],
        ?int $timeout = 60,
        bool $throw = true,
    ): PendingRequest {
        $mergedHeaders = [];
        $headerNames = [];

        // A header keeps the casing it was first given with and takes the last value given for it.
        foreach ([$headers, $configuredHeaders] as $group) {
            foreach ($group as $name => $value) {
                $mergedHeaders[$headerNames[strtolower($name)] ??= $name] = $value;
            }
        }

        $client = Http::baseUrl($baseUrl)
            ->withTelescopeTags([TelescopeTag::Ai])
            ->withHeaders($mergedHeaders);

        if ($timeout !== null) {
            $client->timeout($timeout);
        }

        if ($throw) {
            $client->throw();
        }

        return $client;
    }

    /**
     * Select a boot-registered connection without retaining dynamic provider names.
     */
    protected function httpConnection(Provider $provider): string
    {
        $name = AiManager::HTTP_CONNECTION . '.' . $provider->name();

        return Http::hasConnection($name) ? $name : AiManager::HTTP_CONNECTION;
    }
}
