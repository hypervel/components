<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use Hypervel\Support\Collection;
use Hypervel\Support\Traits\ForwardsCalls;
use Symfony\Component\Mailer\SentMessage as SymfonySentMessage;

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
        $hasAttachments = (new Collection($this->sentMessage->getOriginalMessage()->getAttachments()))->isNotEmpty(); // @phpstan-ignore method.notFound (the mailer always sends a Symfony Email)

        return [
            'hasAttachments' => $hasAttachments,
            'sentMessage' => $hasAttachments ? base64_encode(serialize($this->sentMessage)) : $this->sentMessage,
        ];
    }

    /**
     * Marshal the object from its serialized data.
     */
    public function __unserialize(array $data): void
    {
        $hasAttachments = ($data['hasAttachments'] ?? false) === true;

        $this->sentMessage = $hasAttachments ? unserialize(base64_decode($data['sentMessage'])) : $data['sentMessage'];
    }
}
