<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Http;

use GuzzleHttp\Psr7\Query;
use Hypervel\Container\Container;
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
use function is_array;
use function is_numeric;
use function json_decode;
use function preg_match;
use function strlen;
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
        $type = HttpMessageType::incomingRequest();
        $bodyLimit = $policy->getHttpBodyLimit($type);
        $collection = $policy->getDataCollection();
        $includeQuery = $collection !== null && ! $collection->getUrlQueryParams()->isOff();
        $includeHeaders = $collection !== null && ! $collection->getHttpHeaders()['request']->isOff();
        $includeCookies = $collection !== null && ! $collection->getCookies()->isOff();

        $method = $request->getMethod();
        $uri = $request->getSchemeAndHttpHost() . $request->getBaseUrl() . $request->getPathInfo();
        $server = $policy->shouldCollectUserInfo() ? ['REMOTE_ADDR' => $request->server->get('REMOTE_ADDR')] : [];
        if (! $includeQuery && ! $includeHeaders && ! $includeCookies && $bodyLimit === null) {
            return new ServerRequest($method, $uri, serverParams: $server);
        }

        // @TODO: Inject HttpData once sentry/sentry uses the active client's
        // RequestIntegration. Its global processor retains the first request fetcher across app reloads.
        $httpData = Container::getInstance()->make(HttpData::class);
        if ($includeQuery) {
            $query = $request->server->getString('QUERY_STRING');
            if ($query !== '') {
                $uri .= '?' . $httpData->redactor->query($query);
            }
        }

        $headers = $includeHeaders ? $httpData->headers($policy, $type, $request->headers->all()) : [];

        $body = '';
        $parsed = null;
        if ($bodyLimit !== null) {
            [$body, $parsed] = $this->collectBody($request, $bodyLimit, $httpData, $headers);
        }

        try {
            // Set valid headers together instead of cloning the request for each header.
            $serverRequest = new ServerRequest($method, $uri, $headers, $body, serverParams: $server);
        } catch (InvalidArgumentException) {
            $serverRequest = new ServerRequest($method, $uri, [], $body, serverParams: $server);

            foreach ($headers as $name => $values) {
                try {
                    $serverRequest = $serverRequest->withHeader((string) $name, $values);
                } catch (InvalidArgumentException) {
                    // Invalid headers must not drop the event.
                }
            }
        }

        if ($includeCookies) {
            $cookies = [];
            foreach ($request->cookies->all() as $name => $value) {
                $cookies[$name] = $httpData->cookie($name, $value);
            }
            $serverRequest = $serverRequest->withCookieParams($cookies);
        }

        return $parsed === null ? $serverRequest : $serverRequest->withParsedBody($parsed);
    }

    /**
     * @param array<array-key, list<string>> $headers
     * @return array{string, null|array<array-key, mixed>}
     */
    private function collectBody(Request $request, int $limit, HttpData $httpData, array &$headers): array
    {
        $length = $request->headers->get('Content-Length');
        if (is_numeric($length) && (int) $length > $limit) {
            return ['', null];
        }

        $body = $request->getContent();
        $size = strlen($body);
        if ($size > $limit) {
            return ['', null];
        }

        $contentType = (string) $request->headers->get('Content-Type');
        $fields = $this->bodyFields($request, $body, $contentType);
        if ($fields === null) {
            if ($headers === [] && $contentType !== '') {
                $headers['content-type'] = [$contentType];
            }

            return [$body, null];
        }

        // Otherwise the SDK measures the encoded, masked array against the raw request limit.
        if ($size > 0) {
            $headers['content-length'] ??= [(string) $size];
        }

        return ['', $httpData->redactor->fields($fields, httpInput: true)];
    }

    /** @return null|array<array-key, mixed> */
    private function bodyFields(Request $request, string $body, string $contentType): ?array
    {
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));
        if ($mediaType === 'application/x-www-form-urlencoded') {
            return $request->request->all() ?: Query::parse($body);
        }
        if ($mediaType === 'multipart/form-data') {
            return $request->request->all();
        }

        if ($mediaType !== 'application/json' && ! preg_match('{^application/[^/;\s]+\+json$}', $mediaType)) {
            return null;
        }

        $decoded = json_decode($body, true);

        // Sentry reads the stream for empty arrays, scalars and malformed JSON.
        return is_array($decoded) && $decoded !== [] ? $decoded : null;
    }
}
