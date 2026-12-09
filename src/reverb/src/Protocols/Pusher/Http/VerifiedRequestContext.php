<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Protocols\Pusher\Http;

use Hypervel\Reverb\Application;
use Hypervel\Reverb\Protocols\Pusher\Contracts\ScopedChannelManager;

final readonly class VerifiedRequestContext
{
    /**
     * Create a new verified request context instance.
     *
     * @param array<array-key, mixed> $query
     */
    public function __construct(
        public Application $application,
        public ScopedChannelManager $channels,
        public string $body,
        public array $query,
    ) {
    }
}
