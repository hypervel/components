<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Exporters;

use BadMethodCallException;
use ErrorException;
use Hypervel\Coroutine\Coroutine;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use RuntimeException;
use Throwable;

use function fflush;
use function fwrite;
use function sprintf;
use function strlen;

/**
 * @TODO: Remove once the minimum OpenTelemetry SDK leaves other coroutines' warnings
 * alone and propagates cancellation without wrapping it in a failed future.
 * See https://github.com/open-telemetry/opentelemetry-php/pull/2232 for warning handling.
 *
 * @implements TransportInterface<'application/json'>
 */
class ConsoleTransport implements TransportInterface
{
    /** @var null|resource */
    private $stream;

    /**
     * Open an independent stdout stream for this exporter.
     */
    public function __construct()
    {
        $stream = @fopen('php://stdout', 'ab');

        if ($stream === false) {
            throw new ErrorException('Unable to open stdout for OpenTelemetry.');
        }

        $this->stream = $stream;
    }

    /**
     * Get the format used by the console exporters.
     */
    public function contentType(): string
    {
        return 'application/json';
    }

    /**
     * Write a batch to stdout.
     *
     * @return FutureInterface<null>
     */
    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        if ($this->stream === null) {
            return new ErrorFuture(new BadMethodCallException('Transport closed'));
        }

        try {
            $written = @fwrite($this->stream, $payload);
        } catch (Throwable $exception) {
            // Console exporters can discard a failed future or turn it into false.
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            return new ErrorFuture($exception);
        }

        $length = strlen($payload);

        if ($written !== $length) {
            return new ErrorFuture(new RuntimeException(sprintf('Write failure, wrote %d of %d bytes', $written, $length)));
        }

        return new CompletedFuture(null);
    }

    /**
     * Flush and release the stream.
     */
    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        $flushed = $this->forceFlush($cancellation);
        $this->stream = null;

        return $flushed;
    }

    /**
     * Flush the stream while it is open.
     */
    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->stream !== null && @fflush($this->stream);
    }
}
