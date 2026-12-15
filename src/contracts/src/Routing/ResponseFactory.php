<?php

declare(strict_types=1);

namespace Hypervel\Contracts\Routing;

use BackedEnum;
use Closure;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Response;
use Hypervel\Http\StreamedEvent;
use Hypervel\Support\Uri;
use SplFileInfo;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

interface ResponseFactory
{
    /**
     * Create a new response instance.
     *
     * @param array<string, mixed> $headers
     */
    public function make(mixed $content = '', int $status = 200, array $headers = []): Response;

    /**
     * Create a new "no content" response.
     *
     * @param array<string, mixed> $headers
     */
    public function noContent(int $status = 204, array $headers = []): Response;

    /**
     * Create a new response for a given view.
     *
     * @param array<int, string>|string $view
     * @param array<string, mixed> $data
     * @param array<string, mixed> $headers
     */
    public function view(array|string $view, array $data = [], int $status = 200, array $headers = []): Response;

    /**
     * Create a new JSON response instance.
     *
     * @param array<string, mixed> $headers
     */
    public function json(mixed $data = [], int $status = 200, array $headers = [], int $options = 0): JsonResponse;

    /**
     * Create a new JSONP response instance.
     *
     * @param array<string, mixed> $headers
     */
    public function jsonp(string $callback, mixed $data = [], int $status = 200, array $headers = [], int $options = 0): JsonResponse;

    /**
     * Create a new Markdown response instance.
     *
     * @param array<string, mixed> $headers
     */
    public function markdown(string $content = '', int $status = 200, array $headers = []): Response;

    /**
     * Create a new event stream response.
     *
     * @param Closure(): iterable<mixed> $callback
     * @param array<string, mixed> $headers
     * @return IterableStreamedResponse
     */
    public function eventStream(Closure $callback, array $headers = [], StreamedEvent|string|null $endStreamWith = '</stream>'): StreamedResponse;

    /**
     * Create a new streamed response instance.
     *
     * @param null|(callable(): mixed) $callback
     * @param array<string, mixed> $headers
     */
    public function stream(?callable $callback = null, int $status = 200, array $headers = []): StreamedResponse;

    /**
     * Create a new streamed JSON response instance.
     *
     * @param array<array-key, mixed> $data
     * @param array<string, mixed> $headers
     */
    public function streamJson(array $data, int $status = 200, array $headers = [], int $encodingOptions = JsonResponse::DEFAULT_ENCODING_OPTIONS): StreamedJsonResponse;

    /**
     * Create a new streamed response instance as a file download.
     *
     * @param callable(): mixed $callback
     * @param array<string, mixed> $headers
     */
    public function streamDownload(callable $callback, ?string $name = null, array $headers = [], string $disposition = 'attachment'): StreamedResponse;

    /**
     * Create a new file download response.
     *
     * @param array<string, mixed> $headers
     */
    public function download(SplFileInfo|string $file, ?string $name = null, array $headers = [], string $disposition = 'attachment'): BinaryFileResponse;

    /**
     * Return the raw contents of a binary file.
     *
     * @param array<string, mixed> $headers
     */
    public function file(SplFileInfo|string $file, array $headers = []): BinaryFileResponse;

    /**
     * Create a new redirect response to the given path.
     *
     * @param array<string, mixed> $headers
     */
    public function redirectTo(Uri|string $path, int $status = 302, array $headers = [], ?bool $secure = null): RedirectResponse;

    /**
     * Create a new redirect response to a named route.
     *
     * @param array<string, mixed> $headers
     */
    public function redirectToRoute(BackedEnum|string $route, mixed $parameters = [], int $status = 302, array $headers = []): RedirectResponse;

    /**
     * Create a new redirect response to a controller action.
     *
     * @param array<int, string>|string $action
     * @param array<string, mixed> $headers
     */
    public function redirectToAction(array|string $action, mixed $parameters = [], int $status = 302, array $headers = []): RedirectResponse;

    /**
     * Create a new redirect response, while putting the current URL in the session.
     *
     * @param array<string, mixed> $headers
     */
    public function redirectGuest(Uri|string $path, int $status = 302, array $headers = [], ?bool $secure = null): RedirectResponse;

    /**
     * Create a new redirect response to the previously intended location.
     *
     * @param (Closure(): string)|string $default
     * @param array<string, mixed> $headers
     */
    public function redirectToIntended(Closure|string $default = '/', int $status = 302, array $headers = [], ?bool $secure = null): RedirectResponse;
}
