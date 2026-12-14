<?php

declare(strict_types=1);

namespace Hypervel\Mail\Mailables;

use Hypervel\Support\Collection;
use Hypervel\Support\Stringable;
use Hypervel\Support\Traits\Conditionable;

use function array_merge;

class Headers
{
    use Conditionable;

    /**
     * Create a new instance of headers for a message.
     *
     * @param null|string $messageId the message's message ID
     * @param array<int, string> $references the message IDs that are referenced by the message
     * @param array<string, string> $text the message's text headers
     */
    public function __construct(
        public ?string $messageId = null,
        public array $references = [],
        public array $text = []
    ) {
    }

    /**
     * Set the message ID.
     *
     * @return $this
     */
    public function messageId(string $messageId): static
    {
        $this->messageId = $messageId;

        return $this;
    }

    /**
     * Set the message IDs referenced by this message.
     *
     * @param array<int, string> $references
     * @return $this
     */
    public function references(array $references): static
    {
        $this->references = array_merge($this->references, $references);

        return $this;
    }

    /**
     * Set the headers for this message.
     *
     * @param array<string, string> $text
     * @return $this
     */
    public function text(array $text): static
    {
        $this->text = array_merge($this->text, $text);

        return $this;
    }

    /**
     * Get the references header as a string.
     */
    public function referencesString(): string
    {
        return (new Collection($this->references))
            ->map(fn ($messageId) => (new Stringable($messageId))->start('<')->finish('>')->value())
            ->implode(' ');
    }
}
