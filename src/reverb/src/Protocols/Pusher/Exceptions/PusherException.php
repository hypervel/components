<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Protocols\Pusher\Exceptions;

use Exception;

use function json_encode;

abstract class PusherException extends Exception
{
    /**
     * @var int
     */
    protected $code;

    /**
     * @var string
     */
    protected $message;

    /**
     * Get the Pusher formatted error payload.
     *
     * @return array{event: string, data: false|string}
     */
    public function payload(): array
    {
        return [
            'event' => 'pusher:error',
            'data' => json_encode([
                'code' => $this->code,
                'message' => $this->clientMessage(),
            ]),
        ];
    }

    /**
     * Get the client-facing exception message.
     */
    protected function clientMessage(): string
    {
        return $this->message;
    }
}
