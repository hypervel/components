<?php

declare(strict_types=1);

namespace Hypervel\Notifications\Messages;

class DatabaseMessage
{
    /**
     * Create a new database message.
     *
     * @param array<array-key, mixed> $data
     */
    public function __construct(
        public array $data = []
    ) {
    }
}
