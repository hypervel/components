<?php

declare(strict_types=1);

namespace Hypervel\Inertia\DevTools;

use Hypervel\Http\Request;
use Hypervel\Http\UploadedFile;
use Hypervel\Inertia\DevTools\Data\IncomingEntry;
use Hypervel\Inertia\DevTools\Data\RequestType;
use Hypervel\Inertia\Support\Header;
use Hypervel\Support\Arr;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

use function array_intersect;
use function array_key_exists;
use function explode;
use function hrtime;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function mb_check_encoding;
use function str_contains;
use function strlen;
use function strtolower;

/**
 * Builds an {@see IncomingEntry} from a request/response pair plus the per-request
 * collector payload. This is pure entry construction: no response mutation, no
 * recording. The recorder owns lineage/header/tag concerns and hands the result here.
 */
class IncomingEntryBuilder
{
    use RedactsSensitiveData;

    protected const int RAW_BODY_LIMIT = 256_000;

    /**
     * Create a new incoming entry builder instance.
     */
    public function __construct(protected SourceLocator $sourceLocator)
    {
    }

    /**
     * Build the entry for the given request and response.
     */
    public function build(Request $request, SymfonyResponse $response, string $id, ?string $batchId, bool $isPrefetch): IncomingEntry
    {
        $keys = $this->normalizeSensitiveKeys(config()->array('inertia.devtools.redact.keys', DevTools::DEFAULT_REDACT_KEYS));
        $headers = $this->normalizeSensitiveKeys(config()->array('inertia.devtools.redact.headers', DevTools::DEFAULT_REDACT_HEADERS));

        $entry = new IncomingEntry($id);
        $entry->tabUuid = DevToolsHeader::read($request, DevToolsHeader::DEVTOOLS_TAB);
        $entry->batchId = $batchId;
        $entry->visitId = DevToolsHeader::read($request, DevToolsHeader::DEVTOOLS_VISIT);
        $entry->method = $request->getMethod();
        $entry->url = in_array('url', $keys, true) ? self::REDACTED : $this->redactUrl($request->fullUrl(), $keys);
        $entry->status = $response->getStatusCode();
        $entry->requestType = $this->resolveRequestType($request, $response, $isPrefetch);
        $location = $this->resolveRedirectLocation($response);
        if ($location !== null) {
            $entry->redirectLocation = in_array('redirectlocation', $keys, true) ? self::REDACTED : $this->redactUrl($location, $keys);
        }
        $entry->serverTimingMs = $this->elapsedMs($request);

        $this->mergeCollectorPayload($entry, $request);

        $entry->http = [
            'requestHeaders' => $this->redactHeaders($request->headers->all(), $keys, $headers),
            'responseHeaders' => $this->redactHeaders($response->headers->all(), $keys, $headers),
            'requestBody' => $this->captureRequestBody($request, $keys),
            'responseBody' => $this->captureResponseBody($entry, $request, $response, $keys),
        ];

        if ($this->routeIsEmpty($entry->route)) {
            $entry->route = $this->routeFromRequest($request) ?? $entry->route;
        }

        if ($entry->renderSource === null) {
            $entry->renderSource = $this->renderSourceFromRoute($request);
        }

        return $entry;
    }

    /**
     * Merge the collector payload recorded while rendering into the entry.
     */
    protected function mergeCollectorPayload(IncomingEntry $entry, Request $request): void
    {
        $payload = $request->attributes->get(RequestAttribute::PAYLOAD);

        if (! is_array($payload)) {
            return;
        }

        $entry->component = $this->stringValue($payload, 'component') ?? $entry->component;
        $entry->props = $this->arrayValue($payload, 'props') ?? $entry->props;
        $entry->componentPath = $this->stringValue($payload, 'componentPath') ?? $entry->componentPath;

        $entry->route = $this->routePayload($payload) ?? $entry->route;
        $entry->renderSource = $this->renderSourcePayload($payload) ?? $entry->renderSource;
    }

    /**
     * Read from the masked page so nested props and their HTTP preview share one snapshot.
     *
     * @param array<array-key, mixed> $original
     * @param array<array-key, mixed> $masked
     * @param array<array-key, mixed> $metadata
     * @param array<int, string> $keys
     * @return array<array-key, mixed>
     */
    private function extractPropValues(array $original, array $masked, array $metadata, array $keys): array
    {
        $values = [];
        foreach ($metadata as $path => $_) {
            if (Arr::has($original, $path)) {
                $values[$path] = array_intersect(explode('.', strtolower((string) $path)), $keys) !== []
                    ? self::REDACTED
                    : Arr::get($masked, $path);
            }
        }

        return $values;
    }

    /**
     * Get the given payload value when it is a string.
     *
     * @param array<string, mixed> $payload
     */
    protected function stringValue(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Get the given payload value when it is an array.
     *
     * @param array<string, mixed> $payload
     * @return null|array<array-key, mixed>
     */
    protected function arrayValue(array $payload, string $key): ?array
    {
        $value = $payload[$key] ?? null;

        return is_array($value) ? $value : null;
    }

    /**
     * Get the normalized route from the collector payload.
     *
     * @param array<string, mixed> $payload
     * @return null|array{name: ?string, uri: string, action: ?string, actionSource?: array{file: string, line: int}}
     */
    protected function routePayload(array $payload): ?array
    {
        $route = $this->arrayValue($payload, 'route');

        if ($route === null) {
            return null;
        }

        $normalized = [
            'name' => $route['name'] ?? null,
            'uri' => (string) ($route['uri'] ?? ''),
            'action' => $route['action'] ?? null,
        ];

        $actionSource = $this->arrayValue($route, 'actionSource');

        if ($actionSource !== null) {
            $normalized['actionSource'] = [
                'file' => (string) ($actionSource['file'] ?? ''),
                'line' => (int) ($actionSource['line'] ?? 0),
            ];
        }

        return $normalized;
    }

    /**
     * Get the normalized render source from the collector payload.
     *
     * @param array<string, mixed> $payload
     * @return null|array{file: string, line: int}
     */
    protected function renderSourcePayload(array $payload): ?array
    {
        $renderSource = $this->arrayValue($payload, 'renderSource');

        if ($renderSource === null) {
            return null;
        }

        return [
            'file' => (string) ($renderSource['file'] ?? ''),
            'line' => (int) ($renderSource['line'] ?? 0),
        ];
    }

    /**
     * Resolve the kind of request the entry records.
     */
    protected function resolveRequestType(Request $request, SymfonyResponse $response, ?bool $isPrefetch = null): RequestType
    {
        $isPrefetch ??= $request->prefetch();

        if ($request->header(Header::PRECOGNITION)) {
            return RequestType::Precognition;
        }

        if (! $request->header(Header::INERTIA)) {
            return $this->renderedInertiaPage($request) ? RequestType::Initial : RequestType::Http;
        }

        if ($request->header(DevToolsHeader::DEVTOOLS_DEFERRED)) {
            return RequestType::Deferred;
        }

        if ($request->header(DevToolsHeader::DEVTOOLS_POLL)) {
            return RequestType::Poll;
        }

        if ($request->header(Header::PARTIAL_COMPONENT)) {
            return RequestType::Partial;
        }

        if ($isPrefetch) {
            return RequestType::Prefetch;
        }

        return RequestType::Navigate;
    }

    /**
     * A non-Inertia request that rendered an Inertia page (component present in the
     * collector payload) is the app's initial page load. One that rendered no Inertia
     * page is a plain HTTP request the app serves alongside Inertia.
     */
    protected function renderedInertiaPage(Request $request): bool
    {
        $payload = $request->attributes->get(RequestAttribute::PAYLOAD);

        return is_array($payload)
            && isset($payload['component'])
            && is_string($payload['component'])
            && $payload['component'] !== '';
    }

    /**
     * Resolve the location the response redirects to.
     */
    protected function resolveRedirectLocation(SymfonyResponse $response): ?string
    {
        $location = match (true) {
            $response->getStatusCode() === 409 => $response->headers->get(Header::REDIRECT) ?? $response->headers->get(Header::LOCATION),
            $response->isRedirection() => $response->headers->get('Location'),
            default => null,
        };

        return $location === '' ? null : $location;
    }

    /**
     * Capture the request body.
     *
     * @param list<string> $keys
     * @return array{status: string, value?: mixed, reason?: string}
     */
    protected function captureRequestBody(Request $request, array $keys): array
    {
        $writeMethod = in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true);

        if ($writeMethod && ! $request->header(Header::INERTIA)) {
            return ['status' => 'omitted', 'reason' => 'non-inertia-request'];
        }

        $json = $request->isJson();
        $input = $json ? $request->json()->all() : $request->all();
        if ($input === []) {
            return $json ? ['status' => 'empty'] : $this->captureBodyString($request->getContent() ?: null);
        }

        if (array_key_exists('code', $input)) {
            $input['code'] = self::REDACTED;
        }

        return $this->captureBodyValue($this->redact($json ? $input : $this->summarizeUploads($input), $keys));
    }

    /**
     * Capture the response body.
     *
     * @param list<string> $keys
     * @return array{status: string, value?: mixed, reason?: string}
     */
    protected function captureResponseBody(IncomingEntry $entry, Request $request, SymfonyResponse $response, array $keys): array
    {
        if ($response->headers->hasCacheControlDirective('no-store')) {
            return ['status' => 'omitted', 'reason' => 'no-store'];
        }

        $payload = $request->attributes->get(RequestAttribute::PAYLOAD);
        if (! is_array($payload) || ! array_key_exists('responseBody', $payload)) {
            return $this->captureRawResponseBody($response, $keys);
        }

        $encoded = json_encode($payload['responseBody']);
        $page = $encoded === false ? null : json_decode($encoded, true);
        if (! is_array($page)) {
            return ['status' => 'omitted', 'reason' => 'unserializable'];
        }

        $masked = $this->redact($page, $keys);
        if (is_array($masked['props'] ?? null)) {
            $entry->propValues = $this->extractPropValues($page['props'], $masked['props'], $entry->props, $keys);
        }

        return ['status' => 'present', 'value' => $masked];
    }

    /**
     * Capture the body of a non-Inertia response (plain JSON/text endpoints the app
     * serves alongside Inertia). Binary, streamed, and oversized bodies are omitted.
     *
     * @param list<string> $keys
     * @return array{status: string, value?: mixed, reason?: string}
     */
    protected function captureRawResponseBody(SymfonyResponse $response, array $keys): array
    {
        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));

        if (! $this->isTextualContentType($contentType)) {
            return ['status' => 'omitted', 'reason' => 'non-textual'];
        }

        $content = $response->getContent();

        if ($content === false) {
            return ['status' => 'omitted', 'reason' => 'streamed'];
        }

        if ($content === '') {
            return ['status' => 'empty'];
        }

        if (strlen($content) > self::RAW_BODY_LIMIT) {
            return ['status' => 'omitted', 'reason' => 'too-large'];
        }

        if (str_contains($contentType, 'json')) {
            $decoded = json_decode($content, true);

            if (is_array($decoded)) {
                return $this->captureBodyValue($this->redact($decoded, $keys));
            }
        }

        return $this->captureBodyString($content);
    }

    /**
     * Determine if the content type is textual.
     */
    protected function isTextualContentType(string $contentType): bool
    {
        foreach (['json', 'text/', 'xml', 'javascript'] as $needle) {
            if (str_contains($contentType, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Capture the given body value when it can be encoded.
     *
     * @return array{status: string, value?: mixed, reason?: string}
     */
    protected function captureBodyValue(mixed $value): array
    {
        if (! $this->isEncodable($value)) {
            return ['status' => 'omitted', 'reason' => 'unserializable'];
        }

        return ['status' => 'present', 'value' => $value];
    }

    /**
     * Confirm a value survives JSON encoding with the flags the repository persists it
     * with. An un-encodable value would otherwise throw at save and drop the entry.
     */
    protected function isEncodable(mixed $value): bool
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== false;
    }

    /**
     * Capture the given body string when it is valid UTF-8.
     *
     * @return array{status: string, value?: string, reason?: string}
     */
    protected function captureBodyString(?string $body): array
    {
        if ($body === null || $body === '') {
            return ['status' => 'empty'];
        }

        if (! mb_check_encoding($body, 'UTF-8')) {
            return ['status' => 'omitted', 'reason' => 'binary'];
        }

        return ['status' => 'present', 'value' => $body];
    }

    /**
     * Replace uploaded files with a lightweight summary so binary contents are never
     * serialized into an entry.
     *
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    protected function summarizeUploads(array $input): array
    {
        return collect($input)
            ->map(function (mixed $value): mixed {
                if ($value instanceof UploadedFile) {
                    return $this->summarizeUpload($value);
                }

                return is_array($value) ? $this->summarizeUploads($value) : $value;
            })
            ->all();
    }

    /**
     * Summarize the given uploaded file.
     *
     * @return array{name: ?string, size: null|false|int, mimeType: ?string}
     */
    protected function summarizeUpload(UploadedFile $file): array
    {
        return [
            'name' => $file->getClientOriginalName(),
            'size' => $file->isValid() ? $file->getSize() : null,
            'mimeType' => $file->getClientMimeType(),
        ];
    }

    /**
     * Resolve the render source for route-defined renders (Route::inertia), which have
     * no user-space render call site. The definition location is captured onto the route
     * defaults by the `Route::inertia()` macro when the route is registered.
     *
     * @return null|array{file: string, line: int}
     */
    protected function renderSourceFromRoute(Request $request): ?array
    {
        $source = $request->route()?->defaults[DevTools::RENDER_SOURCE_KEY] ?? null;

        if (! is_array($source) || ! isset($source['file'], $source['line'])) {
            return null;
        }

        return ['file' => (string) $source['file'], 'line' => (int) $source['line']];
    }

    /**
     * Determine if the route carries no information.
     *
     * @param array{name: ?string, uri: string, action: ?string, actionSource?: array{file: string, line: int}} $route
     */
    protected function routeIsEmpty(array $route): bool
    {
        return ($route['name'] ?? null) === null
            && $route['uri'] === ''
            && ($route['action'] ?? null) === null
            && ! array_key_exists('actionSource', $route);
    }

    /**
     * Get the normalized route from the request.
     *
     * @return null|array{name: ?string, uri: string, action: ?string, actionSource?: array{file: string, line: int}}
     */
    protected function routeFromRequest(Request $request): ?array
    {
        $route = $request->route();

        if ($route === null) {
            return null;
        }

        $normalized = [
            'name' => $route->getName(),
            'uri' => '/' . ltrim($route->uri(), '/'),
            'action' => $route->getActionName(),
        ];

        $actionSource = $this->sourceLocator->resolveActionSource(
            $route->getActionName(),
            $route->getAction('uses')
        );

        if ($actionSource !== null) {
            $normalized['actionSource'] = $actionSource;
        }

        return $normalized;
    }

    /**
     * Get the milliseconds elapsed since the request started.
     */
    protected function elapsedMs(Request $request): float
    {
        $start = $request->attributes->get(RequestAttribute::START);

        if (! is_int($start)) {
            return 0.0;
        }

        return (hrtime(true) - $start) / 1_000_000;
    }
}
