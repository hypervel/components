<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

class RequestException extends HttpClientException
{
    public function __construct(public Response $response)
    {
        parent::__construct($this->prepareMessage($response), $response->status());
    }

    protected function prepareMessage(Response $response): string
    {
        $message = "HTTP request returned status code {$response->status()}";
        $request = $response->transferStats?->getRequest();
        if ($request === null || ($host = $request->getUri()->getHost()) === '') {
            return $message;
        }

        $port = $request->getUri()->getPort();
        if ($port !== null) {
            $host .= ':' . $port;
        }

        return "{$message} ({$request->getMethod()} {$host})";
    }
}
