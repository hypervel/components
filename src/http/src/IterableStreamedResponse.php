<?php

declare(strict_types=1);

namespace Hypervel\Http;

use Closure;
use Hypervel\Support\FailureReporter;
use Override;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use Traversable;

/**
 * Retain iterable chunks so the Swoole bridge can stop production after a failed write.
 */
class IterableStreamedResponse extends StreamedResponse
{
    /** @var null|iterable<string> */
    private array|Traversable|null $chunks = null;

    protected bool $cancelOnDisconnect = false;

    /**
     * Create a new iterable streamed response.
     *
     * @param iterable<string> $chunks
     * @param array<array-key, mixed> $headers
     */
    public function __construct(iterable $chunks, int $status = 200, array $headers = [])
    {
        parent::__construct(null, $status, $headers);

        $this->setChunks($chunks);
    }

    /**
     * Cancel response production when the client connection closes.
     */
    public function cancelOnDisconnect(bool $cancel = true): static
    {
        $this->cancelOnDisconnect = $cancel;

        return $this;
    }

    /**
     * Determine whether disconnects should cancel response production.
     */
    public function shouldCancelOnDisconnect(): bool
    {
        return $this->cancelOnDisconnect;
    }

    /**
     * Set the chunks associated with the response.
     *
     * @param iterable<string> $chunks
     */
    #[Override]
    public function setChunks(iterable $chunks): static
    {
        $this->chunks = $chunks;

        return parent::setChunks($chunks);
    }

    /**
     * Set the callback associated with the response.
     */
    #[Override]
    public function setCallback(callable $callback): static
    {
        $this->chunks = null;

        return parent::setCallback($callback);
    }

    /**
     * Send the response content.
     */
    #[Override]
    public function sendContent(): static
    {
        if ($this->chunks === null) {
            return parent::sendContent();
        }

        $primaryException = null;

        try {
            parent::sendContent();
        } catch (Throwable $throwable) {
            $primaryException = $throwable;
        }

        $this->clearChunks($primaryException);

        return $this;
    }

    /**
     * Stream retained chunks through the given writer.
     *
     * @param Closure(string): bool $write
     *
     * @internal
     */
    public function streamTo(Closure $write): bool
    {
        if ($this->chunks === null) {
            return false;
        }

        $primaryException = null;

        try {
            foreach ($this->chunks as $chunk) {
                if (! $write($chunk)) {
                    break;
                }
            }
        } catch (Throwable $throwable) {
            $primaryException = $throwable;
        }

        $this->clearChunks($primaryException);

        return true;
    }

    /**
     * Release retained chunks and propagate the primary failure or cancellation.
     */
    private function clearChunks(?Throwable $primaryException = null): void
    {
        try {
            $this->chunks = null;

            parent::setCallback(static function (): void {
            });
        } catch (Throwable $throwable) {
            $primaryException = FailureReporter::preferCancellation($primaryException, $throwable);
        }

        if ($primaryException !== null) {
            throw $primaryException;
        }
    }
}
