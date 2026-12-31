<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Http;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Redactor;
use Psr\Http\Message\MessageInterface;
use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\DataCollection\HttpBodyCollector;
use Sentry\DataCollection\HttpCookieParser;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\HttpSpanDataCollector;
use Sentry\DataCollection\HttpUrlCollector;
use Sentry\DataCollection\KeyValueDataFilter;

use function in_array;
use function is_array;
use function json_encode;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strtolower;

/**
 * @internal
 */
final readonly class HttpData
{
    private string $sessionCookie;

    public function __construct(public Redactor $redactor, Repository $config)
    {
        $this->sessionCookie = $config->string('session.cookie');
    }

    /**
     * @param array<array-key, array<array-key, null|string>> $headers
     * @return array<array-key, list<string>>
     */
    public function headers(DataCollectionPolicy $policy, HttpMessageType $type, array $headers): array
    {
        $includeQuery = $policy->getDataCollection()?->getUrlQueryParams()->isOff() === false;
        $result = [];
        foreach ($headers as $name => $values) {
            $name = (string) $name;
            $lowerName = strtolower($name);
            if (in_array($lowerName, ['cookie', 'set-cookie'], true)) {
                continue;
            }
            foreach ($this->redactor->headerValues($name, $values, $includeQuery) as $value) {
                if ($value === null) {
                    continue;
                }
                // The SDK only applies its query allowlist to Referer.
                if ($includeQuery && $lowerName !== 'referer' && str_contains($value, '?')
                    && (in_array($lowerName, ['location', 'content-location', 'x-inertia-location', 'x-inertia-redirect'], true)
                        || str_starts_with($value, '//') || preg_match('~^[a-z][a-z0-9+.-]*://~i', $value))) {
                    $value = HttpUrlCollector::collect($policy, $type, $value) ?? KeyValueDataFilter::FILTERED_VALUE;
                }
                $result[$name][] = $value;
            }
        }

        return $result;
    }

    public function cookie(int|string $name, mixed $value): mixed
    {
        $name = (string) $name;

        if ($this->redactor->isSensitive($name)
            || str_starts_with($name, 'remember_')
            || $this->sessionCookie === $name) {
            return KeyValueDataFilter::FILTERED_VALUE;
        }

        return $this->redactor->snapshot($value);
    }

    /** @return array<string, mixed> */
    public function clientSpan(DataCollectionPolicy $policy, HttpMessageType $type, MessageInterface $message): array
    {
        $collection = $policy->getDataCollection();
        if ($collection === null) {
            return [];
        }

        $data = [];
        $request = $type->isRequest();
        if (! $collection->getHttpHeaders()[$request ? 'request' : 'response']->isOff()) {
            $data = HttpSpanDataCollector::collectHeaders($policy, $type, $this->headers($policy, $type, $message->getHeaders()));
        }

        if (! $collection->getCookies()->isOff()) {
            $pairs = $request
                ? HttpCookieParser::splitCookieHeaders($message->getHeader('Cookie'))
                : HttpCookieParser::splitSetCookieHeaders($message->getHeader('Set-Cookie'));
            $cookies = [];
            foreach ($pairs as [$name, $value]) {
                $cookies[] = [$name, $this->cookie($name, $value)];
            }
            $data += HttpSpanDataCollector::collectCookiePairs($policy, $type, $cookies);
        }

        if ($policy->getHttpBodyLimit($type) !== null
            && ($request || ! preg_match('/(?:^|,)\s*no-store\s*(?:,|$)/i', $message->getHeaderLine('Cache-Control')))) {
            $data += $this->spanBody($type, HttpBodyCollector::collectPsr7Message($policy, $type, $message));
        }

        return $data;
    }

    /**
     * Apply field rules between SDK decoding and span encoding.
     *
     * @param null|array<array-key, mixed>|string $body
     * @return array<string, string>
     */
    public function spanBody(HttpMessageType $type, array|string|null $body): array
    {
        if ($body === null) {
            return [];
        }

        $request = $type->isRequest();
        if (is_array($body)) {
            $fields = $this->redactor->fields($body, httpInput: $request);
            $body = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: KeyValueDataFilter::FILTERED_VALUE;
        }

        return [($request ? 'http.request.body.data' : 'http.response.body.data') => $body];
    }
}
