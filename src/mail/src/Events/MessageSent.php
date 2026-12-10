<?php

declare(strict_types=1);

namespace Hypervel\Mail\Events;

use Exception;
use Hypervel\Mail\SentMessage;
use Hypervel\Support\Collection;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

use function base64_decode;
use function base64_encode;
use function serialize;
use function unserialize;

/**
 * @property Email $message
 */
class MessageSent
{
    /**
     * Create a new event instance.
     *
     * @param array<string, mixed> $data
     */
    public function __construct(
        public SentMessage $sent,
        public array $data = []
    ) {
    }

    /**
     * Get the serializable representation of the object.
     */
    public function __serialize(): array
    {
        $hasAttachments = (new Collection($this->message->getAttachments()))->isNotEmpty();

        return [
            'sent' => $this->sent,
            'data' => $hasAttachments ? base64_encode(serialize($this->data)) : $this->data,
            'hasAttachments' => $hasAttachments,
        ];
    }

    /**
     * Marshal the object from its serialized data.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->sent = $data['sent'];

        $this->data = (($data['hasAttachments'] ?? false) === true)
            ? unserialize(base64_decode($data['data']))
            : $data['data'];
    }

    /**
     * Dynamically get the original message.
     */
    public function __get(string $key): RawMessage
    {
        if ($key === 'message') {
            return $this->sent->getOriginalMessage();
        }

        throw new Exception('Unable to access undefined property on ' . __CLASS__ . ': ' . $key);
    }
}
