<?php

declare(strict_types=1);

namespace Hypervel\Ai\Gateway\Concerns;

use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Psr7\Exception\TimeoutException;
use GuzzleHttp\Psr7\Utils;
use Hypervel\Coroutine\Coroutine;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

trait BuffersErrorResponses
{
    /**
     * Buffer a streamed error response so its status and headers remain usable if the body cannot be read.
     */
    private function bufferErrorResponse(ResponseInterface $response): ResponseInterface
    {
        $body = $response->getBody();

        if ($body->isSeekable()) {
            return $response;
        }

        try {
            $contents = $body->getContents();

            // A response listener may already have read the body and cached the decoded JSON.
            if ($contents === '') {
                return $response;
            }
        } catch (RuntimeException $failure) {
            // Stream readers also use plain RuntimeException. Subclasses can carry application failures.
            $unreadable = $failure instanceof ResponseTransferException
                || $failure instanceof TimeoutException
                || $failure::class === RuntimeException::class;

            if (! $unreadable || Coroutine::causedByCancellation($failure)) {
                throw $failure;
            }

            $contents = '';
        }

        return $response->withBody(Utils::streamFor($contents));
    }
}
