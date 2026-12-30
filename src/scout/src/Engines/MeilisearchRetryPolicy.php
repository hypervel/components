<?php

declare(strict_types=1);

namespace Hypervel\Scout\Engines;

use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Middleware;
use Hypervel\Coroutine\Coroutine;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

use function in_array;
use function preg_match;

class MeilisearchRetryPolicy
{
    private const array RETRYABLE_STATUS_CODES = [429, 500, 502, 503, 504];

    public static function shouldRetry(RequestInterface $request, ?ResponseInterface $response, ?Throwable $exception): bool
    {
        if ($exception !== null) {
            if ((! $exception instanceof NetworkExceptionInterface && ! $exception instanceof ResponseTimeoutException)
                || Coroutine::causedByCancellation($exception)) {
                return false;
            }
        } elseif ($response === null || ! in_array($response->getStatusCode(), self::RETRYABLE_STATUS_CODES, true)) {
            return false;
        }

        // Even a 503 from a proxy can follow a completed write. Replaying a swap would undo it.
        $read = match ($request->getMethod()) {
            'GET', 'HEAD' => true,
            'POST' => preg_match('~/(?:multi-search|indexes/[^/]+/(?:search|facet-search|similar|documents/fetch))$~D', $request->getUri()->getPath()) === 1,
            default => false,
        };

        return $read && $request->getBody()->isSeekable();
    }

    /**
     * Calculate the delay in milliseconds before the given retry attempt.
     *
     * Attempts are 1-based: the first retry waits $baseDelayMs, the second
     * waits twice that, and so on (exponential backoff).
     */
    public static function nextDelayMs(int $attempt, int $baseDelayMs): int
    {
        return $baseDelayMs * (2 ** ($attempt - 1));
    }

    /**
     * Build a Guzzle retry middleware configured with this policy.
     */
    public static function middleware(int $maxRetries, int $baseDelayMs): callable
    {
        return Middleware::retry(
            static function (int $retriesDone, RequestInterface $request, ?ResponseInterface $response, ?Throwable $exception) use ($maxRetries): bool {
                if ($retriesDone >= $maxRetries || ! self::shouldRetry($request, $response, $exception)) {
                    return false;
                }
                $request->getBody()->rewind();
                return true;
            },
            static fn (int $attempt): int => self::nextDelayMs($attempt, $baseDelayMs),
        );
    }
}
