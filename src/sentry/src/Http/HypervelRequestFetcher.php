<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Http;

use Hypervel\Context\CoroutineContext;
use Hypervel\Context\RequestContext;
use Hypervel\Http\Request;
use InvalidArgumentException;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\DataCollection\HttpMessageType;
use Sentry\Integration\RequestFetcherInterface;
use Sentry\SentrySdk;

use function explode;
use function is_numeric;
use function strtolower;
use function trim;

class HypervelRequestFetcher implements RequestFetcherInterface
{
    /**
     * The context key of the request a child coroutine inherits for Sentry only.
     *
     * Child coroutines keep a reference to the request that started them under this key,
     * leaving the application's request context as the framework set it.
     */
    public const string REQUEST_CONTEXT_KEY = '__sentry.request';

    /**
     * Get the current request, or the request the current coroutine inherited for Sentry.
     *
     * @internal
     */
    public static function currentRequest(): ?Request
    {
        return RequestContext::getOrNull() ?? CoroutineContext::get(self::REQUEST_CONTEXT_KEY);
    }

    /**
     * Fetch the current request as a PSR-7 server request for Sentry.
     */
    public function fetchRequest(): ?ServerRequestInterface
    {
        $request = self::currentRequest();

        // Without a request we are not dealing with an HTTP request
        if ($request === null) {
            return null;
        }

        $policy = DataCollectionPolicy::fromHub(SentrySdk::getCurrentHub());
        $bodyLimit = $policy->getHttpBodyLimit(HttpMessageType::incomingRequest());
        $collection = $policy->getDataCollection();
        $length = $bodyLimit === null ? null : $request->headers->get('Content-Length');
        $canCollectBody = $bodyLimit !== null && (! is_numeric($length) || (int) $length <= $bodyLimit);
        $body = $canCollectBody ? $request->getContent() : '';
        $method = $request->getMethod();
        $uri = $request->getSchemeAndHttpHost() . $request->getBaseUrl() . $request->getPathInfo();
        if ($collection !== null && ! $collection->getUrlQueryParams()->isOff()) {
            $query = $request->server->getString('QUERY_STRING');
            if ($query !== '') {
                $uri .= '?' . $query;
            }
        }

        $server = $policy->shouldCollectUserInfo() ? ['REMOTE_ADDR' => $request->server->get('REMOTE_ADDR')] : [];
        $headers = [];
        if ($collection !== null && ! $collection->getHttpHeaders()['request']->isOff()) {
            $headers = $request->headers->all();
        } elseif ($canCollectBody && ($contentType = $request->headers->all('Content-Type')) !== []) {
            $headers['Content-Type'] = $contentType;
        }

        try {
            // Set valid headers together instead of cloning the request for each header.
            $serverRequest = new ServerRequest($method, $uri, $headers, $body, serverParams: $server);
        } catch (InvalidArgumentException) {
            $serverRequest = new ServerRequest($method, $uri, [], $body, serverParams: $server);

            foreach ($headers as $name => $values) {
                try {
                    // @phpstan-ignore argument.type (PSR-7 rejects a null header value and the catch skips it)
                    $serverRequest = $serverRequest->withHeader((string) $name, $values);
                } catch (InvalidArgumentException) {
                    // Skip the headers PSR-7 rejects, such as null values, so they cannot drop the event
                }
            }
        }

        if ($collection !== null && ! $collection->getCookies()->isOff()) {
            $cookies = [];
            foreach ($request->cookies->all() as $name => $value) {
                $cookies[$name] = SensitiveCookieFilter::filterValue($name, $value);
            }
            $serverRequest = $serverRequest->withCookieParams($cookies);
        }

        return $canCollectBody && $this->isFormRequest($request)
            ? $serverRequest->withParsedBody($request->request->all())
            : $serverRequest;
    }

    /**
     * Determine if the request body is a form.
     */
    private function isFormRequest(Request $request): bool
    {
        $contentType = $request->headers->get('Content-Type');

        if ($contentType === null || $contentType === '') {
            return false;
        }

        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $mediaType === 'application/x-www-form-urlencoded' || $mediaType === 'multipart/form-data';
    }
}
