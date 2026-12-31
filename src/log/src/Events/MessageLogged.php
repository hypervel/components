<?php

declare(strict_types=1);

namespace Hypervel\Log\Events;

use Hypervel\Support\Redactor;

final readonly class MessageLogged
{
    /** @var array<array-key, mixed> */
    public array $context;

    /** @var array<array-key, mixed> */
    public array $extra;

    /**
     * Create a new event instance.
     *
     * @param array<array-key, mixed> $context
     * @param array<array-key, mixed> $extra
     */
    public function __construct(
        public string $level,
        public string $message,
        array $context = [],
        array $extra = [],
        Redactor $redactor = new Redactor,
    ) {
        $this->context = $redactor->logContext($context);
        $this->extra = $redactor->fields($extra);
    }
}
