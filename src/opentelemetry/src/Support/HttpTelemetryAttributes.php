<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Support;

use Hypervel\Support\Redactor;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use Psr\Http\Message\UriInterface;

use function filter_var;
use function str_starts_with;
use function strtolower;
use function substr;

class HttpTelemetryAttributes
{
    // Development-status conventions are defined here rather than imported, because
    // the sem-conv package removes renamed incubating constants in minor releases.
    public const string REQUEST_BODY_SIZE = 'http.request.body.size';

    public const string RESPONSE_BODY_SIZE = 'http.response.body.size';

    /** @var array<string, true> */
    protected array $requestHeaders;

    /** @var array<string, true> */
    protected array $responseHeaders;

    /**
     * Create shared HTTP attribute normalization.
     *
     * @param list<string> $requestHeaders
     * @param list<string> $responseHeaders
     */
    public function __construct(
        protected bool $recordQuery,
        private readonly Redactor $redactor,
        array $requestHeaders,
        array $responseHeaders,
    ) {
        $this->requestHeaders = $this->set($requestHeaders);
        $this->responseHeaders = $this->set($responseHeaders);
    }

    /**
     * Return configured request-header attributes.
     *
     * @param array<array-key, array<string>> $headers
     * @return array<non-empty-string, array<string>>
     */
    public function requestHeaderAttributes(array $headers): array
    {
        return $this->headerAttributes($headers, $this->requestHeaders, HttpAttributes::HTTP_REQUEST_HEADER);
    }

    /**
     * Return configured response-header attributes.
     *
     * @param array<array-key, array<string>> $headers
     * @return array<non-empty-string, array<string>>
     */
    public function responseHeaderAttributes(array $headers): array
    {
        return $this->headerAttributes($headers, $this->responseHeaders, HttpAttributes::HTTP_RESPONSE_HEADER);
    }

    /**
     * Return a redacted query string when query capture is enabled.
     */
    public function query(?string $query): ?string
    {
        if (! $this->recordQuery || $query === null || $query === '') {
            return null;
        }

        return $this->redactor->query($query);
    }

    /**
     * Return the version component from a server protocol token.
     */
    public function protocolVersion(?string $protocolVersion): ?string
    {
        if ($protocolVersion === null) {
            return null;
        }

        return str_starts_with($protocolVersion, 'HTTP/')
            ? substr($protocolVersion, 5)
            : $protocolVersion;
    }

    /**
     * Return a valid non-negative content length.
     */
    public function contentLength(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $length = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0],
        ]);

        return $length === false ? null : $length;
    }

    /**
     * Return a client URL with configured query detail and redacted credentials.
     */
    public function fullUrl(UriInterface $uri): string
    {
        return $this->redactor->url((string) $uri, $this->recordQuery);
    }

    /**
     * Return a low-cardinality HTTP span name.
     *
     * @return ($target is null ? string : non-empty-string)
     */
    public function spanName(string $method, ?string $target = null): string
    {
        $method = $method === HttpAttributes::HTTP_REQUEST_METHOD_VALUE_OTHER ? 'HTTP' : $method;

        return $target === null ? $method : "{$method} {$target}";
    }

    /**
     * Return allowlisted header attributes.
     *
     * @param array<array-key, array<string>> $headers
     * @param array<string, true> $allowlist
     * @return array<non-empty-string, array<string>>
     */
    protected function headerAttributes(array $headers, array $allowlist, string $prefix): array
    {
        if ($allowlist === []) {
            return [];
        }

        $attributes = [];

        foreach ($headers as $name => $values) {
            $normalizedName = strtolower((string) $name);

            if (! isset($allowlist[$normalizedName])) {
                continue;
            }

            $attributes["{$prefix}.{$normalizedName}"] = $this->redactor->headerValues($normalizedName, $values, $this->recordQuery);
        }

        return $attributes;
    }

    /**
     * Convert a string list into a lowercase lookup set.
     *
     * @param list<string> $values
     * @return array<string, true>
     */
    protected function set(array $values): array
    {
        $set = [];

        foreach ($values as $value) {
            $set[strtolower($value)] = true;
        }

        return $set;
    }
}
