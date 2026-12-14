<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Contracts\Routing\ResponseFactory as ResponseFactoryContract;

/**
 * @method static \Symfony\Component\HttpFoundation\BinaryFileResponse download(\SplFileInfo|string $file, string|null $name = null, array<string, mixed> $headers = [], string $disposition = 'attachment')
 * @method static \Hypervel\Http\IterableStreamedResponse eventStream((\Closure(): iterable<mixed>) $callback, array<string, mixed> $headers = [], \Hypervel\Http\StreamedEvent|string|null $endStreamWith = '</stream>')
 * @method static \Symfony\Component\HttpFoundation\BinaryFileResponse file(\SplFileInfo|string $file, array<string, mixed> $headers = [])
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static bool hasMacro(string $name)
 * @method static \Hypervel\Http\JsonResponse json(mixed $data = [], int $status = 200, array<string, mixed> $headers = [], int $options = 0)
 * @method static \Hypervel\Http\JsonResponse jsonp(string $callback, mixed $data = [], int $status = 200, array<string, mixed> $headers = [], int $options = 0)
 * @method static void macro(string $name, callable|object $macro)
 * @method static \Hypervel\Http\Response make(mixed $content = '', int $status = 200, array<string, mixed> $headers = [])
 * @method static \Hypervel\Http\Response markdown(string $content = '', int $status = 200, array<string, mixed> $headers = [])
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static \Hypervel\Http\Response noContent(int $status = 204, array<string, mixed> $headers = [])
 * @method static \Hypervel\Http\RedirectResponse redirectGuest(\Hypervel\Support\Uri|string $path, int $status = 302, array<string, mixed> $headers = [], bool|null $secure = null)
 * @method static \Hypervel\Http\RedirectResponse redirectTo(\Hypervel\Support\Uri|string $path, int $status = 302, array<string, mixed> $headers = [], bool|null $secure = null)
 * @method static \Hypervel\Http\RedirectResponse redirectToAction(array<int, string>|string $action, mixed $parameters = [], int $status = 302, array<string, mixed> $headers = [])
 * @method static \Hypervel\Http\RedirectResponse redirectToIntended((\Closure(): string)|string $default = '/', int $status = 302, array<string, mixed> $headers = [], bool|null $secure = null)
 * @method static \Hypervel\Http\RedirectResponse redirectToRoute(\BackedEnum|string $route, mixed $parameters = [], int $status = 302, array<string, mixed> $headers = [])
 * @method static \Symfony\Component\HttpFoundation\StreamedResponse stream(null|(callable(): mixed) $callback = null, int $status = 200, array<string, mixed> $headers = [])
 * @method static \Symfony\Component\HttpFoundation\StreamedResponse streamDownload((callable(): mixed) $callback, string|null $name = null, array<string, mixed> $headers = [], string $disposition = 'attachment')
 * @method static \Symfony\Component\HttpFoundation\StreamedJsonResponse streamJson(array<array-key, mixed> $data, int $status = 200, array<string, mixed> $headers = [], int $encodingOptions = 15)
 * @method static \Hypervel\Http\Response view(array<int, string>|string $view, array<string, mixed> $data = [], int $status = 200, array<string, mixed> $headers = [])
 *
 * @see \Hypervel\Routing\ResponseFactory
 */
class Response extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return ResponseFactoryContract::class;
    }
}
