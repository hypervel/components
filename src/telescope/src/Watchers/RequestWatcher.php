<?php

declare(strict_types=1);

namespace Hypervel\Telescope\Watchers;

use Closure;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Contracts\View\View;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Http\Response as HypervelResponse;
use Hypervel\HttpServer\Events\RequestHandled;
use Hypervel\Support\Json;
use Hypervel\Support\Str;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\FormatModel;
use Hypervel\Telescope\IncomingEntry;
use Hypervel\Telescope\JsonNormalizer;
use Hypervel\Telescope\Telescope;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

use function array_map;
use function array_replace;
use function array_replace_recursive;
use function array_values;
use function array_walk_recursive;
use function count;
use function floor;
use function get_class;
use function get_debug_type;
use function in_array;
use function is_array;
use function is_object;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_last_error;
use function memory_get_peak_usage;
use function method_exists;
use function round;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;

class RequestWatcher extends Watcher
{
    /**
     * The entries repository.
     */
    protected EntriesRepository $entriesRepository;

    /**
     * Register the watcher.
     */
    public function register(Application $app): void
    {
        $this->entriesRepository = $app->make(EntriesRepository::class);

        $app->make(Dispatcher::class)
            ->listen(RequestHandled::class, [$this, 'recordRequest']);
    }

    /**
     * Record an incoming HTTP request.
     */
    public function recordRequest(RequestHandled $event): void
    {
        if (! Telescope::isRecording()
            || $this->shouldIgnoreHttpMethod($event)
            || $this->shouldIgnoreStatusCode($event)
        ) {
            return;
        }

        Telescope::recordRequest(IncomingEntry::make([
            'ip_address' => $event->request->ip(),
            'uri' => $this->hideQueryParameters(str_replace($event->request->root(), '', $event->request->fullUrl()) ?: '/'),
            'method' => $event->request->method(),
            'controller_action' => $event->request->route()?->getActionName(),
            // Closure middleware would otherwise be stored as an empty JSON object.
            'middleware' => array_map(
                static fn (Closure|string $middleware): string => $middleware instanceof Closure ? 'Closure' : $middleware,
                array_values($event->request->route()?->gatherMiddleware() ?? []),
            ),
            'headers' => $this->headers($event->request->headers->all()),
            'payload' => $this->payload($this->input($event->request)),
            'session' => $this->sessionVariables($event->request),
            'response_headers' => $this->headers($event->response->headers->all()),
            'response_status' => $event->response->getStatusCode(),
            'response' => $this->response($event->response),
            'context' => $this->facadeContext(),
            'coroutine_context' => $this->getContext(),
            'duration' => floor($event->request->startedAt()->diffInMilliseconds()),
            'memory' => round(memory_get_peak_usage(true) / 1024 / 1024, 1),
        ]));

        Telescope::store($this->entriesRepository);
        Telescope::stopRecording();
    }

    /**
     * Determine if the request should be ignored based on its method.
     */
    protected function shouldIgnoreHttpMethod(RequestHandled $event): bool
    {
        $methods = $this->options['ignore_http_methods'] ?? [];

        if ($methods === []) {
            return false;
        }

        $actual = strtolower($event->request->method());

        foreach ($methods as $method) {
            if ($actual === strtolower($method)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine if the request should be ignored based on its status code.
     */
    protected function shouldIgnoreStatusCode(RequestHandled $event): bool
    {
        return in_array(
            $event->response->getStatusCode(),
            $this->options['ignore_status_codes'] ?? [],
            true,
        );
    }

    /**
     * Format the given payload.
     *
     * @param array<array-key, mixed>|string $payload
     * @return array<array-key, mixed>|string
     */
    protected function payload(array|string $payload): array|string
    {
        if (is_string($payload)) {
            return $this->contentWithinLimits($payload) ? $payload : Telescope::PURGED_VALUE;
        }

        return $this->hideParameters($payload, request: true);
    }

    /**
     * Extract the session variables from the given request.
     *
     * @return array<array-key, mixed>
     */
    private function sessionVariables(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }

        $session = $request->session()->all();

        $url = $session['url']['intended'] ?? null;
        if (is_string($url) && ($masked = $this->hideQueryParameters($url)) !== $url) {
            $session = array_replace($session, ['url' => array_replace($session['url'], ['intended' => $masked])]);
        }

        return $this->hideParameters($session);
    }

    /**
     * Extract the input from the given request.
     *
     * @return array<array-key, mixed>|string
     */
    private function input(Request $request): array|string
    {
        if (Str::startsWith(strtolower($request->headers->get('Content-Type') ?? ''), 'text/plain')) {
            return (string) $request->getContent();
        }

        $files = $request->files->all();
        if ($files === []) {
            return $request->input();
        }

        array_walk_recursive($files, static function (?UploadedFile &$file): void {
            if ($file === null) {
                return;
            }

            $file = [
                'name' => $file->getClientOriginalName(),
                'size' => $file->isFile() ? ($file->getSize() / 1000) . 'KB' : '0',
            ];
        });

        return array_replace_recursive($request->input(), $files);
    }

    /**
     * Format the given response object.
     *
     * @return array<array-key, mixed>|string
     */
    protected function response(Response $response): array|string
    {
        if ($response instanceof RedirectResponse) {
            return 'Redirected to ' . $this->hideQueryParameters($response->getTargetUrl());
        }

        if ($response->headers->hasCacheControlDirective('no-store')) {
            return Telescope::PURGED_VALUE;
        }

        if ($response instanceof HypervelResponse && $response->getOriginalContent() instanceof View) {
            return [
                'view' => $response->getOriginalContent()->getPath(),
                'data' => $this->extractDataFromView($response->getOriginalContent()),
            ];
        }

        $content = $response->getContent();

        if (is_string($content)) {
            $contentType = strtolower($response->headers->get('Content-Type') ?? '');
            if (! $this->contentWithinLimits($content)) {
                return str_starts_with($contentType, 'text/html') ? 'HTML Response' : Telescope::PURGED_VALUE;
            }

            // One container of the storage limit is reserved for the entry-content root.
            $maximumContainers = Json::MAXIMUM_NESTING_DEPTH - 1;
            $decoded = json_decode($content, true, $maximumContainers + 1);
            $jsonError = json_last_error();

            if (is_array($decoded) && $jsonError === JSON_ERROR_NONE) {
                return $this->hideParameters($decoded);
            }

            if ($jsonError === JSON_ERROR_DEPTH) {
                return Telescope::PURGED_VALUE;
            }

            // Scalar JSON such as 0, false or null is shown as sent instead of being labeled empty or HTML.
            if (Str::startsWith($contentType, 'text/plain')
                || ($jsonError === JSON_ERROR_NONE && Str::contains($contentType, ['/json', '+json']))
            ) {
                return $content;
            }
        }

        if ($content === '') {
            return 'Empty Response';
        }

        return 'HTML Response';
    }

    /**
     * Determine if the content is within the set limits.
     */
    public function contentWithinLimits(string $content): bool
    {
        $limit = $this->options['size_limit'] ?? 64;

        return strlen($content) <= $limit * 1024;
    }

    /** @return array<array-key, mixed>|string */
    protected function extractDataFromView(View $view): array|string
    {
        $remainingBytes = (int) (($this->options['size_limit'] ?? 64) * 1024) - 2;
        $data = [];
        foreach ($view->getData() as $key => $value) {
            $remainingBytes -= strlen(Json::encode((string) $key, JSON_INVALID_UTF8_SUBSTITUTE)) + ($data === [] ? 1 : 2);
            if ($remainingBytes < 0) {
                return Telescope::PURGED_VALUE;
            }

            if ($value instanceof Model) {
                $value = FormatModel::given($value);
            } elseif (is_object($value)) {
                $value = [
                    'class' => get_class($value),
                    'properties' => method_exists($value, 'formatForTelescope') ? $value->formatForTelescope() : $value,
                ];
            }

            $data[$key] = JsonNormalizer::normalize($value, $remainingBytes);
            if ($remainingBytes < 0) {
                return Telescope::PURGED_VALUE;
            }
        }

        return $this->hideParameters($data);
    }

    /**
     * Get the coroutine context data for the request.
     *
     * @return array<array-key, mixed>
     */
    protected function getContext(): array
    {
        $result = [];
        foreach (CoroutineContext::getContainer() as $key => $value) {
            if (is_object($value)) {
                $value = 'object(' . get_class($value) . ')';
            } elseif (is_array($value)) {
                $value = 'array(' . count($value) . ')';
            } elseif (is_string($value)) {
                // Packages keep session IDs and access tokens here, so the value itself is never stored.
                $value = 'string(' . strlen($value) . ')';
            } elseif ($value !== null && ! is_scalar($value)) {
                // A resource cannot be stored as JSON and would lose the whole batch of entries.
                $value = get_debug_type($value);
            }
            $result[$key] = $value;
        }

        return $result;
    }
}
