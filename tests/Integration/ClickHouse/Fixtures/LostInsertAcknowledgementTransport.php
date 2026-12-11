<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\ClickHouse\Fixtures;

use Closure;
use Hypervel\ClickHouse\Client\Endpoint;
use Hypervel\ClickHouse\Client\Request;
use Hypervel\ClickHouse\Client\Response;
use Hypervel\ClickHouse\Client\Transport;
use Hypervel\ClickHouse\Client\UploadReader;
use Hypervel\ClickHouse\Exceptions\ConnectionException;

class LostInsertAcknowledgementTransport extends Transport
{
    /**
     * Select the insert whose real successful acknowledgement will be lost to its caller.
     */
    public function __construct(Endpoint $endpoint, protected string $insertSql)
    {
        parent::__construct($endpoint);
    }

    /**
     * Complete the real server insert, then inject a lost acknowledgement at the transfer boundary.
     *
     * @param array<string, bool|float|int|string> $settings
     * @param Closure(string): bool $push
     * @param list<string> $headers
     */
    public function send(Request $request, Response $response, UploadReader $upload, array $settings, Closure $push, string $contentType, ?float $timeout, ?float $connectionDeadline, array $headers = []): void
    {
        parent::send($request, $response, $upload, $settings, $push, $contentType, $timeout, $connectionDeadline, $headers);

        if ($request->sql === $this->insertSql) {
            $response->transferCompleted = false;
            $response->curlError = CURLE_RECV_ERROR;

            throw new ConnectionException('Simulated acknowledgement loss after server completion.', $response->endpoint, $response->queryId, CURLE_RECV_ERROR, request: $request);
        }
    }
}
