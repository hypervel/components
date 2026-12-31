<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\TransferStats;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\Client\PendingRequest;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Json;
use Hypervel\Support\Redactor;
use Hypervel\Support\Str;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\Telescope;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Throwable;
use UnitEnum;

use function array_key_exists;
use function array_map;
use function array_merge;
use function floor;
use function Hypervel\Support\enum_value;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function json_last_error;
use function mb_check_encoding;
use function mb_strcut;
use function parse_str;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strspn;
use function strtolower;

class ClientRequestWatcher extends Watcher
{
    private const string MIDDLEWARE_NAME = 'telescope';

    protected const int DEFAULT_REQUEST_SIZE_LIMIT = 64;

    /**
     * Register the watcher.
     *
     * The middleware persists for the worker lifetime and affects every Guzzle client.
     */
    #[BootOnly]
    public function register(Application $app): void
    {
        Client::pushGlobalMiddleware($this->recordRequests(...), self::MIDDLEWARE_NAME);
    }

    /**
     * Record each completed Guzzle request.
     */
    protected function recordRequests(callable $handler): callable
    {
        return function (RequestInterface $request, #[SensitiveParameter] array $options) use ($handler): PromiseInterface {
            if (! Telescope::isRecording()
                || ($options['telescope_enabled'] ?? null) === false
                || $this->shouldIgnoreHost($request->getUri()->getHost())
            ) {
                return $handler($request, $options);
            }

            $customTags = array_map(
                fn ($tag) => $tag instanceof UnitEnum ? (string) enum_value($tag) : $tag,
                $options['telescope_tags'] ?? [],
            );

            // Guzzle applies the request options and middleware after this point and calls on_stats once
            // per redirect, so keep the last prepared request and record once when the transfer settles.
            $stats = null;
            $callerOnStats = $options['on_stats'] ?? null;
            $options['on_stats'] = static function (TransferStats $transferStats) use (&$stats, $callerOnStats): void {
                $stats = $transferStats;

                if ($callerOnStats !== null) {
                    $callerOnStats($transferStats);
                }
            };

            return $handler($request, $options)->then(
                function (ResponseInterface $response) use ($request, $options, $customTags, &$stats): ResponseInterface {
                    $this->recordTransfer($request, $stats, $response, $options, $customTags);

                    return $response;
                },
                function (mixed $reason) use ($request, $options, $customTags, &$stats): PromiseInterface {
                    $response = $reason instanceof ResponseException && ! $reason instanceof ResponseTransferException
                        ? $reason->getResponse()
                        : null;
                    $this->recordTransfer($request, $stats, $response, $options, $customTags);

                    return Create::rejectionFor($reason);
                }
            );
        };
    }

    /**
     * Record a settled transfer.
     *
     * The last transfer stats hold the prepared request of the final redirect, including the
     * request options and middleware changes; the entry request is used when there are none.
     *
     * @param array<string, mixed> $options
     * @param array<array-key, string> $customTags
     */
    protected function recordTransfer(RequestInterface $request, ?TransferStats $stats, ?ResponseInterface $response, #[SensitiveParameter] array $options, array $customTags): void
    {
        $request = $stats?->getRequest() ?? $request;
        $content = [
            'method' => $request->getMethod(),
            'uri' => $this->redactor->url((string) $request->getUri()),
            'headers' => $this->redactor->headers($request->getHeaders()),
            'payload' => $this->buildPayload($request, $options),
        ];

        if ($response !== null) {
            $content = array_merge($content, $this->getResponse($response));
        }

        if ($stats?->getTransferTime() !== null) {
            $content['duration'] = floor($stats->getTransferTime() * 1000);
        }

        Telescope::recordClientRequest(
            IncomingEntry::make($content)
                ->tags(array_merge([$request->getUri()->getHost()], $customTags))
        );
    }

    /**
     * Determine whether to ignore this request based on its host.
     */
    protected function shouldIgnoreHost(string $host): bool
    {
        return in_array($host, $this->options['ignore_hosts'] ?? [], true);
    }

    /**
     * Build the request payload, using structured Hypervel data when available.
     *
     * When the request originated from Hypervel's HTTP client, the caller's
     * structured payload is available in the `hypervel_data` Guzzle option.
     * Body replacements made later by before-sending callbacks do not rewrite
     * those original options, so this describes caller intent and may differ
     * from bytes replaced later in the handler stack. Raw and third-party
     * traffic is parsed from the PSR-7 body instead.
     *
     * @param array<string, mixed> $options
     * @return array<array-key, mixed>|string
     */
    protected function buildPayload(RequestInterface $request, #[SensitiveParameter] array $options): array|string
    {
        if (isset($options[PendingRequest::DATA_OPTION])) {
            return $this->structuredPayload($request, $options[PendingRequest::DATA_OPTION]);
        }

        return $this->getRequestPayload($request);
    }

    /**
     * Format the structured payload from Hypervel's HTTP client.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>|string
     */
    protected function structuredPayload(RequestInterface $request, array $data): array|string
    {
        $isMultipart = str_contains(
            strtolower($request->getHeaderLine('content-type')),
            'multipart'
        );

        if ($isMultipart) {
            $data = $this->formatMultipartData($data);
        }

        return $this->payload($data);
    }

    /**
     * Format multipart data for display.
     *
     * @param array<int, array{name: array-key, contents: mixed, ...}> $data
     * @return array<array-key, mixed>
     */
    protected function formatMultipartData(array $data): array
    {
        $payload = [];
        $repeated = [];
        foreach ($data as $part) {
            $name = $part['name'];
            $value = $part['contents'];
            if ($this->redactor->isSensitive((string) $name, httpInput: true)) {
                $value = Redactor::REDACTED;
            } elseif ($value instanceof UploadedFile || $value instanceof StreamInterface || (is_string($value) && ! mb_check_encoding($value, 'UTF-8'))) {
                $size = is_string($value) ? strlen($value) : $value->getSize();
                $value = [
                    'name' => $part['filename'] ?? ($value instanceof UploadedFile ? $value->getClientOriginalName() : null),
                    'size' => $size !== null ? ($size / 1000) . 'KB' : null,
                    'headers' => $this->redactor->headers($part['headers'] ?? []),
                ];
            }

            if (! array_key_exists($name, $payload)) {
                $payload[$name] = $value;
            } else {
                if (! isset($repeated[$name])) {
                    $payload[$name] = [$payload[$name]];
                    $repeated[$name] = true;
                }
                $payload[$name][] = $value;
            }
        }

        return $payload;
    }

    /**
     * Format the structured payload with size limit and parameter hiding.
     *
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>|string
     */
    protected function payload(array $payload): array|string
    {
        return $this->formatStructuredPayload(
            $payload,
            ($this->options['request_size_limit'] ?? self::DEFAULT_REQUEST_SIZE_LIMIT) * 1024,
            request: true,
        );
    }

    /**
     * Format a structured payload for entry storage.
     *
     * @param array<array-key, mixed> $payload
     * @return array<array-key, mixed>|string
     */
    protected function formatStructuredPayload(array $payload, int $sizeLimit, bool $request = false): array|string
    {
        $masked = $this->redactor->fields($payload, httpInput: $request);

        // One container of the storage limit is reserved for the entry-content root.
        $maximumContainers = Json::MAXIMUM_NESTING_DEPTH - 1;
        $encoded = json_encode($masked, Telescope::CONTENT_JSON_FLAGS, $maximumContainers);

        if ($encoded === false) {
            return Telescope::PURGED_VALUE;
        }

        if (strlen($encoded) >= $sizeLimit) {
            return ($this->options['truncate_oversized'] ?? false)
                ? mb_strcut($encoded, 0, $sizeLimit, 'UTF-8') . ' (truncated...)'
                : Telescope::PURGED_VALUE;
        }

        return $masked;
    }

    private function readBody(StreamInterface $stream, int $sizeLimit, bool $truncate): ?string
    {
        $size = $truncate ? null : $stream->getSize();
        if (! $truncate && ($sizeLimit <= 0 || ($size !== null && $size >= $sizeLimit))) {
            return null;
        }

        $position = $stream->tell();
        try {
            $stream->rewind();
            $content = ! $truncate && $size === null
                ? Utils::copyToString($stream, $sizeLimit)
                : $stream->getContents();

            return ! $truncate && strlen($content) >= $sizeLimit ? null : $content;
        } finally {
            $stream->seek($position);
        }
    }

    /**
     * Extract the payload from the raw PSR-7 request body.
     *
     * @return array<array-key, mixed>|string
     */
    protected function getRequestPayload(RequestInterface $request): array|string
    {
        $contentType = strtolower($request->getHeaderLine('content-type'));
        if (str_starts_with($contentType, 'multipart/')) {
            return Telescope::PURGED_VALUE;
        }

        $stream = $request->getBody();
        $truncate = $this->options['truncate_oversized'] ?? false;

        if (! $stream->isSeekable()) {
            return Telescope::PURGED_VALUE;
        }

        try {
            $sizeLimit = ($this->options['request_size_limit'] ?? self::DEFAULT_REQUEST_SIZE_LIMIT) * 1024;

            $content = $this->readBody($stream, $sizeLimit, $truncate);
            if ($content === null) {
                return Telescope::PURGED_VALUE;
            }

            $maximumContainers = Json::MAXIMUM_NESTING_DEPTH - 1;
            $decoded = json_decode($content, true, $maximumContainers + 1);
            $jsonError = json_last_error();

            if (is_array($decoded) && $jsonError === JSON_ERROR_NONE) {
                return $this->formatStructuredPayload(
                    $decoded,
                    $sizeLimit,
                    request: true,
                );
            }

            if (str_contains($contentType, 'application/x-www-form-urlencoded')) {
                parse_str($content, $form);

                return $this->formatStructuredPayload(
                    $form,
                    $sizeLimit,
                    request: true,
                );
            }

            $firstContentByte = $content[strspn($content, " \t\n\r")] ?? null;

            if ($jsonError !== JSON_ERROR_NONE
                && (str_contains($contentType, '/json')
                    || str_contains($contentType, '+json')
                    || $firstContentByte === '{'
                    || $firstContentByte === '[')
            ) {
                return Telescope::PURGED_VALUE;
            }

            return strlen($content) >= $sizeLimit
                ? mb_strcut($content, 0, $sizeLimit, 'UTF-8') . ' (truncated...)'
                : $content;
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            return Telescope::PURGED_VALUE . ': ' . $e->getMessage();
        }
    }

    /**
     * Extract response data from the PSR-7 response.
     *
     * @return array<string, mixed>
     */
    protected function getResponse(ResponseInterface $response): array
    {
        return [
            'response_status' => $response->getStatusCode(),
            'response_headers' => $this->redactor->headers($response->getHeaders()),
            'response' => $this->getResponsePayload($response),
        ];
    }

    /**
     * Extract the payload from the PSR-7 response body.
     *
     * @return array<array-key, mixed>|string
     */
    protected function getResponsePayload(ResponseInterface $response): array|string
    {
        $statusCode = $response->getStatusCode();
        if ($statusCode >= 300 && $statusCode < 400) {
            return 'Redirected to ' . $this->redactor->url($response->getHeaderLine('Location'));
        }
        if (preg_match('/(?:^|,)\s*no-store\s*(?:,|$)/i', $response->getHeaderLine('Cache-Control'))) {
            return Telescope::PURGED_VALUE;
        }

        $stream = $response->getBody();
        if (! $stream->isSeekable()) {
            return 'Streamed Response';
        }

        $truncate = $this->options['truncate_oversized'] ?? false;

        try {
            $sizeLimit = ($this->options['response_size_limit'] ?? 64) * 1024;
            $contentType = strtolower($response->getHeaderLine('content-type'));
            $content = $this->readBody($stream, $sizeLimit, $truncate);
            if ($content === null) {
                return str_starts_with($contentType, 'text/html') ? 'HTML Response' : Telescope::PURGED_VALUE;
            }

            $maximumContainers = Json::MAXIMUM_NESTING_DEPTH - 1;
            $decoded = json_decode($content, true, $maximumContainers + 1);
            $jsonError = json_last_error();

            if (is_array($decoded) && $jsonError === JSON_ERROR_NONE) {
                return $this->formatStructuredPayload(
                    $decoded,
                    $sizeLimit,
                );
            }

            if ($jsonError === JSON_ERROR_DEPTH) {
                return Telescope::PURGED_VALUE;
            }

            // Scalar JSON such as 0, false or null is shown as sent instead of being labeled empty or HTML.
            if (Str::startsWith($contentType, 'text/plain')
                || ($jsonError === JSON_ERROR_NONE && Str::contains($contentType, ['/json', '+json']))
            ) {
                return strlen($content) >= $sizeLimit
                    ? mb_strcut($content, 0, $sizeLimit, 'UTF-8') . ' (truncated...)'
                    : $content;
            }

            if ($content === '') {
                return 'Empty Response';
            }
        } catch (Throwable $e) {
            if (Coroutine::causedByCancellation($e)) {
                throw $e;
            }

            return Telescope::PURGED_VALUE . ': ' . $e->getMessage();
        }

        return 'HTML Response';
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        Client::removeGlobalMiddleware(self::MIDDLEWARE_NAME);
    }
}
