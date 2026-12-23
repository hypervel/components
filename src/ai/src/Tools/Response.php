<?php

declare(strict_types=1);

namespace Hypervel\Ai\Tools;

use Stringable;

class Response implements Stringable
{
    /**
     * Create a new tool response.
     *
     * @param null|array<string, mixed> $data
     */
    public function __construct(
        public readonly Stringable|string $text,
        public readonly ?array $data = null,
    ) {
    }

    /**
     * Get the text the model reads.
     */
    public function __toString(): string
    {
        return (string) $this->text;
    }
}
