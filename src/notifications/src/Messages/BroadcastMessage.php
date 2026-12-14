<?php

declare(strict_types=1);

namespace Hypervel\Notifications\Messages;

use Hypervel\Bus\Queueable;

class BroadcastMessage
{
    use Queueable;

    /**
     * Create a new message instance.
     *
     * @param array<array-key, mixed> $data the data for the notification
     */
    public function __construct(
        public array $data
    ) {
    }

    /**
     * Set the message data.
     *
     * @param array<array-key, mixed> $data
     * @return $this
     */
    public function data(array $data): static
    {
        $this->data = $data;

        return $this;
    }
}
