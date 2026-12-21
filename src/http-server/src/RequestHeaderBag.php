<?php

declare(strict_types=1);

namespace Hypervel\HttpServer;

use Override;
use Symfony\Component\HttpFoundation\HeaderBag;

use function array_values;
use function implode;
use function is_array;
use function str_contains;
use function str_replace;
use function strtolower;
use function strtr;

/**
 * Store Swoole's already-separated headers directly, avoiding HeaderBag::set()
 * normalization for every header while still parsing Cache-Control once.
 *
 * @internal
 */
final class RequestHeaderBag extends HeaderBag
{
    /**
     * Common Swoole names already in HeaderBag form and their server equivalents.
     */
    public const array SERVER_KEYS = [
        'accept' => 'HTTP_ACCEPT',
        'accept-encoding' => 'HTTP_ACCEPT_ENCODING',
        'accept-language' => 'HTTP_ACCEPT_LANGUAGE',
        'authorization' => 'HTTP_AUTHORIZATION',
        'cache-control' => 'HTTP_CACHE_CONTROL',
        'connection' => 'HTTP_CONNECTION',
        'content-length' => 'HTTP_CONTENT_LENGTH',
        'content-type' => 'HTTP_CONTENT_TYPE',
        'cookie' => 'HTTP_COOKIE',
        'host' => 'HTTP_HOST',
        'origin' => 'HTTP_ORIGIN',
        'referer' => 'HTTP_REFERER',
        'sec-ch-ua' => 'HTTP_SEC_CH_UA',
        'sec-ch-ua-mobile' => 'HTTP_SEC_CH_UA_MOBILE',
        'sec-ch-ua-platform' => 'HTTP_SEC_CH_UA_PLATFORM',
        'sec-fetch-dest' => 'HTTP_SEC_FETCH_DEST',
        'sec-fetch-mode' => 'HTTP_SEC_FETCH_MODE',
        'sec-fetch-site' => 'HTTP_SEC_FETCH_SITE',
        'sec-fetch-user' => 'HTTP_SEC_FETCH_USER',
        'upgrade-insecure-requests' => 'HTTP_UPGRADE_INSECURE_REQUESTS',
        'user-agent' => 'HTTP_USER_AGENT',
        'x-forwarded-for' => 'HTTP_X_FORWARDED_FOR',
        'x-forwarded-host' => 'HTTP_X_FORWARDED_HOST',
        'x-forwarded-port' => 'HTTP_X_FORWARDED_PORT',
        'x-forwarded-proto' => 'HTTP_X_FORWARDED_PROTO',
        'x-request-id' => 'HTTP_X_REQUEST_ID',
    ];

    /**
     * @param array<array-key, null|array<array-key, null|string>|string> $headers
     */
    public function __construct(array $headers = [])
    {
        foreach ($headers as $key => $values) {
            if (! isset(self::SERVER_KEYS[$key])) {
                $key = strtolower((string) $key);

                if (str_contains($key, '_')) {
                    $key = str_replace('_', '-', $key);
                }
            }

            $this->headers[$key] = is_array($values)
                ? array_values($values)
                : [$values];
        }

        if (isset($this->headers['cache-control'])) {
            $this->cacheControl = $this->parseCacheControl(
                implode(', ', $this->headers['cache-control'])
            );
        }
    }

    /**
     * Get the first header value, translating underscores only when present.
     */
    #[Override]
    public function get(string $key, ?string $default = null): ?string
    {
        $key = str_contains($key, '_') ? strtr($key, self::UPPER, self::LOWER) : strtolower($key);
        $values = $this->headers[$key] ?? null;

        return $values ? $values[0] : $default;
    }
}
