<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines;

use Hypervel\Contracts\Debug\ShouldntReport;
use Hypervel\Coroutine\Coroutine;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Swoole\Coroutine\CanceledException;
use Throwable;
use Typesense\Exceptions\TypesenseClientError;

/**
 * @TODO: Remove once the minimum typesense/typesense-php stops retrying canceled
 * requests. ApiCall retries arbitrary exceptions but lets client errors without
 * an HTTP status escape on the first attempt.
 */
class TypesenseHttpClient implements ClientInterface
{
    /**
     * Create a new Typesense HTTP client.
     */
    public function __construct(private readonly ClientInterface $client)
    {
    }

    /**
     * Send the request without replaying canceled writes.
     */
    #[Override]
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        try {
            return $this->client->sendRequest($request);
        } catch (Throwable $exception) {
            if (! Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }

            // @phpstan-ignore hypervel.cancellation.exactType (only direct cancellation is silent, cleanup failures must still be reported)
            if ($exception instanceof CanceledException) {
                throw new class('The Typesense request was canceled.', 0, $exception) extends TypesenseClientError implements ShouldntReport {
                };
            }

            throw new TypesenseClientError($exception->getMessage(), previous: $exception);
        }
    }
}
