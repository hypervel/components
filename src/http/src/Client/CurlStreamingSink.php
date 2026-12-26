<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use CurlHandle;
use GuzzleHttp\Psr7\BufferStream;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Hypervel\Contracts\Container\Transient;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

use function curl_pause;
use function strlen;

/**
 * Buffer unread bytes independently of the lifetime of the cURL transfer.
 *
 * @internal
 */
class CurlStreamingSink implements StreamInterface, Transient
{
    use StreamDecoratorTrait;

    private BufferStream $stream;

    private ?CurlHandle $handle = null;

    private bool $paused = false;

    /**
     * Create the receive buffer.
     */
    public function __construct()
    {
        $this->stream = new BufferStream;
    }

    /**
     * Bind flow control to the active transfer only.
     */
    public function setHandle(?CurlHandle $handle): void
    {
        $this->handle = $handle;
        $this->paused = false;
    }

    /**
     * Accept the whole chunk and pause further reads at the high-water mark.
     */
    public function write(string $string): int
    {
        // BufferStream also returns zero for an empty write, which must not pause the transfer.
        if ($string === '') {
            return 0;
        }

        if ($this->stream->write($string) === 0 && $this->handle !== null) {
            $this->paused = true;

            if (curl_pause($this->handle, CURLPAUSE_RECV) !== CURLE_OK) {
                throw new RuntimeException('Unable to pause the streaming response.');
            }
        }

        return strlen($string);
    }

    /**
     * Resume a paused transfer and report whether it supplied bytes immediately.
     */
    public function resume(): bool
    {
        if (! $this->paused) {
            return false;
        }

        // Resuming can synchronously fill the buffer and pause the sink again.
        $this->paused = false;

        // @phpstan-ignore argument.type (the sink pauses only while it has a handle)
        if (curl_pause($this->handle, CURLPAUSE_CONT) !== CURLE_OK) {
            throw new RuntimeException('Unable to resume the streaming response.');
        }

        return ! $this->stream->eof();
    }

    /**
     * Determine whether the receive buffer is empty.
     *
     * @phpstan-impure Native cURL calls can invoke write() between checks.
     */
    public function eof(): bool
    {
        return $this->stream->eof();
    }

    /**
     * Drain the buffer without copying it in chunks.
     */
    public function getContents(): string
    {
        return $this->stream->getContents();
    }
}
