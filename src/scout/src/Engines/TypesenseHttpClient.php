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
 * @TODO: Remove once the minimum Typesense SDK stops retrying canceled requests.
 * https://github.com/typesense/typesense-php/pull/134 still retries PSR-18 exceptions
 * that wrap cancellation. ApiCall doesn't retry a TypesenseClientError without an HTTP status.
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
