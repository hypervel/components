<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use InvalidArgumentException;
use SensitiveParameter;

use function array_key_exists;

final class ReservedOptions
{
    /**
     * Prevent construction of this static utility.
     */
    private function __construct()
    {
    }

    /**
     * Reject options whose ownership belongs to dedicated APIs.
     *
     * @param array<string, mixed> $options
     */
    public static function reject(#[SensitiveParameter] array $options, bool $allowHandlerOptions, string $source): void
    {
        $messages = [
            'pool' => 'HTTP clients are not object-pooled; named connections share their low-level transport handler automatically.',
            'handler' => 'Use PendingRequest::setHandler() to provide a request-specific handler.',
            'cookies' => 'Use PendingRequest::withCookie() or withCookies() to seed the request-owned cookie jar.',
            'max_host_connections' => 'Guzzle applies connection caps through a shared multi-handler, which cannot be driven safely by concurrent coroutines. Use bounded coroutine fan-out or rate limiting instead.',
            'max_total_connections' => 'Guzzle applies connection caps through a shared multi-handler, which cannot be driven safely by concurrent coroutines. Use bounded coroutine fan-out or rate limiting instead.',
        ];

        if (! $allowHandlerOptions) {
            $messages['transport'] = 'Use PendingRequest::transport() or configure the transport through Factory::registerConnection().';
            $messages['transport_sharing'] = 'Configure transport sharing through Factory::registerConnection().';
            $messages['max_idle_handles'] = 'Configure idle handle retention through Factory::registerConnection().';
            $messages['max_idle_multi_handlers'] = 'Configure idle multi-handler retention through Factory::registerConnection().';
        }

        foreach ($messages as $key => $remedy) {
            if (array_key_exists($key, $options)) {
                throw new InvalidArgumentException(
                    "The [{$key}] option is not allowed in {$source}. {$remedy}"
                );
            }
        }
    }
}
