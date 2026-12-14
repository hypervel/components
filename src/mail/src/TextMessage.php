<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use Hypervel\Contracts\Mail\Attachable;
use Hypervel\Support\Traits\ForwardsCalls;

/**
 * @mixin Message
 */
class TextMessage
{
    use ForwardsCalls;

    /**
     * Create a new text message instance.
     */
    public function __construct(
        protected Message $message
    ) {
    }

    /**
     * Embed a file in the message and get the CID.
     */
    public function embed(Attachable|Attachment|string $file): string
    {
        return '';
    }

    /**
     * Embed in-memory data in the message and get the CID.
     *
     * @param resource|string $data
     */
    public function embedData(mixed $data, string $name, ?string $contentType = null): string
    {
        return '';
    }

    /**
     * Dynamically pass missing methods to the underlying message instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardDecoratedCallTo($this->message, $method, $parameters);
    }
}
