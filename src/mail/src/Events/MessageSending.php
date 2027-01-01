<?php

declare(strict_types=1);

namespace Hypervel\Mail\Events;

use Hypervel\Support\Traits\CancelableEvent;
use Symfony\Component\Mime\Email;

class MessageSending
{
    use CancelableEvent;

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
