<?php

declare(strict_types=1);

namespace Hypervel\Mail\Events;

use Symfony\Component\Mime\Email;

class MessageSending
{
    /**
     * Create a new event instance.
     *
     * @param array<string, mixed> $data
     */
    public function __construct(
        public Email $message,
        public array $data = [],
    ) {
    }
}
