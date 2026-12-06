<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Broadcasting;

use Hypervel\Broadcasting\Channel;
use Hypervel\Contracts\Broadcasting\HasBroadcastChannel;

class GlobalChannel extends Channel
{
    /**
     * Create a channel that bypasses tenant prefixing.
     */
    public function __construct(Channel|HasBroadcastChannel|string $channel)
    {
        parent::__construct(
            $channel instanceof Channel ? (string) $channel : $channel,
        );
    }
}
