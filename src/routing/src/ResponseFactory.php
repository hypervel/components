<?php

declare(strict_types=1);

namespace Hypervel\Routing;

use BackedEnum;
use Closure;
use Hypervel\Contracts\Routing\ResponseFactory as FactoryContract;
use Hypervel\Contracts\View\Factory as ViewFactory;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Response;
use Hypervel\Http\StreamedEvent;
use Hypervel\Routing\Exceptions\StreamedResponseException;
use Hypervel\Support\Js;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Uri;
use InvalidArgumentException;
use ReflectionFunction;
use SplFileInfo;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

use function array_merge;
use function is_array;
use function is_null;
use function is_numeric;
use function is_string;
use function mb_strlen;
use function str_repeat;
use function str_replace;
use function strpbrk;

class ResponseFactory implements FactoryContract
{
    use Macroable;

    /**
     * The view factory instance.
     */
    protected ViewFactory $view;

    /**
     * The redirector instance.
     */
    protected Redirector $redirector;

    /**
     * Create a new response factory instance.
     */
    public function __construct(ViewFactory $view, Redirector $redirector)
    {
        $this->view = $view;
        $this->redirector = $redirector;
    }

    /**
     * Create a new response instance.
     */
    public function make(mixed $content = '', int $status = 200, array $headers = []): Response
    {
        return new Response($content, $status, $headers);
    }

    /**
     * Create a new "no content" response.
     */
    public function noContent(int $status = 204, array $headers = []): Response
    {
        return $this->make('', $status, $headers);
    }

    /**
     * Create a new response for a given view.
     */
    public function view(array|string $view, array $data = [], int $status = 200, array $headers = []): Response
    {
        if (is_array($view)) {
            return $this->make($this->view->first($view, $data), $status, $headers);
        }

        return $this->make($this->view->make($view, $data), $status, $headers);
    }

    /**
     * Create a new JSON response instance.
     */
    public function json(mixed $data = [], int $status = 200, array $headers = [], int $options = 0): JsonResponse
    {
        return new JsonResponse($data, $status, $headers, $options);
    }

    /**
     * Create a new JSONP response instance.
     */
    public function jsonp(string $callback, mixed $data = [], int $status = 200, array $headers = [], int $options = 0): JsonResponse
    {
        return $this->json($data, $status, $headers, $options)->setCallback($callback);
    }

    /**
     * Create a new Markdown response instance.
     */
    public function markdown(string $content = '', int $status = 200, array $headers = []): Response
    {
        return $this->make($content, $status, array_merge($headers, [
            'Content-Type' => 'text/markdown',
        ]));
    }

    /**
     * Create a new event stream response.
     *
     * @return IterableStreamedResponse
     */
    public function eventStream(Closure $callback, array $headers = [], StreamedEvent|string|null $endStreamWith = '</stream>'): StreamedResponse
    {
        /** @var IterableStreamedResponse $response */
        $response = $this->stream(function () use ($callback, $endStreamWith) {
            try {
                foreach ($callback() as $message) {
                    yield $this->formatStreamedEvent($message);
                }

                if (filled($endStreamWith)) {
                    yield $this->formatStreamedEvent($endStreamWith);
                }
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                report($e);
            }
        }, 200, array_merge($headers, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]));

        return $response;
    }

    /**
     * Format a server-sent event as a complete stream chunk.
     */
    private function formatStreamedEvent(mixed $message): string
    {
        $event = 'update';

        if ($message instanceof StreamedEvent) {
            $event = $message->event;

            // A line break in the name would start another field or another event.
            if (strpbrk($event, "\r\n") !== false) {
                throw new InvalidArgumentException('A streamed event name may not contain a line break.');
            }

            $message = $message->data;
        }

        if (! is_string($message) && ! is_numeric($message)) {
            $message = Js::encode($message);
        }

        $message = (string) $message;

        if (strpbrk($message, "\r\n") !== false) {
            // Normalize CRLF first so the carriage-return pass does not create an extra data line.
            $message = str_replace(["\r\n", "\r"], "\n", $message);
            $message = str_replace("\n", "\ndata: ", $message);
        }

        return "event: {$event}\ndata: {$message}\n\n";
    }

    /**
     * Create a new streamed response instance.
     *
     * Generator callbacks are invoked once and retained as iterable chunks so the
     * Swoole bridge can stop production immediately after a failed socket write.
     */
    public function stream(?callable $callback = null, int $status = 200, array $headers = []): StreamedResponse
    {
        if ($callback !== null) {
            $callback = Closure::fromCallable($callback);

            if ((new ReflectionFunction($callback))->isGenerator()) {
                return new IterableStreamedResponse(
                    $callback(),
                    $status,
                    array_merge($headers, ['X-Accel-Buffering' => 'no'])
                );
            }
        }

        return new StreamedResponse($callback, $status, $headers);
    }

    /**
     * Create a new streamed JSON response instance.
     */
    public function streamJson(array $data, int $status = 200, array $headers = [], int $encodingOptions = JsonResponse::DEFAULT_ENCODING_OPTIONS): StreamedJsonResponse
    {
        return new StreamedJsonResponse($data, $status, $headers, $encodingOptions);
    }

    /**
     * Create a new streamed response instance as a file download.
     *
     * @throws StreamedResponseException
     */
    public function streamDownload(callable $callback, ?string $name = null, array $headers = [], string $disposition = 'attachment'): StreamedResponse
    {
        $withWrappedException = function () use ($callback) {
            try {
                $callback();
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                throw new StreamedResponseException($e);
            }
        };

        $response = new StreamedResponse($withWrappedException, 200, $headers);

        if (! is_null($name)) {
            $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
                $disposition,
                $name,
                $this->fallbackName($name)
            ));
        }

        return $response;
    }

    /**
     * Create a new file download response.
     */
    public function download(SplFileInfo|string $file, ?string $name = null, array $headers = [], string $disposition = 'attachment'): BinaryFileResponse
    {
        $response = new BinaryFileResponse($file, 200, $headers, true, $disposition);

        if (! is_null($name)) {
            return $response->setContentDisposition($disposition, $name, $this->fallbackName($name));
        }

        return $response;
    }

    /**
     * Convert the string to ASCII characters that are equivalent to the given name.
     */
    protected function fallbackName(string $name): string
    {
        $fallback = str_replace('%', '', Str::ascii($name));

        return $fallback !== '' ? $fallback : str_repeat('_', mb_strlen($name));
    }

    /**
     * Return the raw contents of a binary file.
     */
    public function file(SplFileInfo|string $file, array $headers = []): BinaryFileResponse
    {
        return new BinaryFileResponse($file, 200, $headers);
    }

    /**
     * Create a new redirect response to the given path.
     */
    public function redirectTo(Uri|string $path, int $status = 302, array $headers = [], ?bool $secure = null): RedirectResponse
    {
        return $this->redirector->to($path, $status, $headers, $secure);
    }

    /**
     * Create a new redirect response to a named route.
     */
    public function redirectToRoute(BackedEnum|string $route, mixed $parameters = [], int $status = 302, array $headers = []): RedirectResponse
    {
        return $this->redirector->route($route, $parameters, $status, $headers);
    }

    /**
     * Create a new redirect response to a controller action.
     */
    public function redirectToAction(array|string $action, mixed $parameters = [], int $status = 302, array $headers = []): RedirectResponse
    {
        return $this->redirector->action($action, $parameters, $status, $headers);
    }

    /**
     * Create a new redirect response, while putting the current URL in the session.
     */
    public function redirectGuest(Uri|string $path, int $status = 302, array $headers = [], ?bool $secure = null): RedirectResponse
    {
        return $this->redirector->guest($path, $status, $headers, $secure);
    }

    /**
     * Create a new redirect response to the previously intended location.
     *
     * @param (Closure(): string)|string $default
     */
    public function redirectToIntended(Closure|string $default = '/', int $status = 302, array $headers = [], ?bool $secure = null): RedirectResponse
    {
        return $this->redirector->intended($default, $status, $headers, $secure);
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
