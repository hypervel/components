<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use Hypervel\Support\Traits\ForwardsCalls;
use Symfony\Component\Mailer\SentMessage as SymfonySentMessage;
use Symfony\Component\Mime\Email;

use function base64_decode;
use function base64_encode;
use function serialize;
use function unserialize;

/**
 * @mixin SymfonySentMessage
 */
class SentMessage
{
    use ForwardsCalls;

    /**
     * Create a new SentMessage instance.
     */
    public function __construct(
        protected SymfonySentMessage $sentMessage
    ) {
    }

    /**
     * Get the underlying Symfony Email instance.
     */
    public function getSymfonySentMessage(): SymfonySentMessage
    {
        return $this->sentMessage;
    }

    /**
     * Dynamically pass missing methods to the Symfony instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->forwardCallTo($this->sentMessage, $method, $parameters);
    }

    /**
     * Get the serializable representation of the object.
     */
    public function __serialize(): array
    {
        $originalMessage = $this->sentMessage->getOriginalMessage();
        $hasAttachments = $originalMessage instanceof Email
            && $originalMessage->getAttachments() !== [];

        return [
            'hasAttachments' => $hasAttachments,
            'sentMessage' => $hasAttachments ? base64_encode(serialize($this->sentMessage)) : $this->sentMessage,
        ];
    }

    /**
     * Marshal the object from its serialized data.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $hasAttachments = ($data['hasAttachments'] ?? false) === true;

        $this->sentMessage = $hasAttachments ? unserialize(base64_decode($data['sentMessage'])) : $data['sentMessage'];
    }
}
