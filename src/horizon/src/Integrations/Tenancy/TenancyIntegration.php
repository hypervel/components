<?php

declare(strict_types=1);

namespace Hypervel\Horizon\Integrations\Tenancy;

use Hypervel\Horizon\Horizon;
use Hypervel\Queue\Jobs\JobContext;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\TenancyManager;

use function in_array;
use function is_string;

class TenancyIntegration
{
    /**
     * Register the Horizon tenancy tagger for the worker lifetime.
     */
    #[BootOnly]
    public function boot(): void
    {
        Horizon::useTenancyIntegration($this);
    }

    /**
     * Append the payload's effective tenant tag when absent.
     *
     * @param array<int, string> $tags
     * @param array<string, mixed> $payload
     * @return array<int, string>
     */
    public function appendTag(array $tags, array $payload): array
    {
        $tenantKey = JobContext::value($payload, TenancyManager::LOG_CONTEXT_KEY);

        if (! is_string($tenantKey) || $tenantKey === '') {
            return $tags;
        }

        $tag = 'tenant:' . $tenantKey;

        if (! in_array($tag, $tags, true)) {
            $tags[] = $tag;
        }

        return $tags;
    }
}
