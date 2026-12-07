<?php

declare(strict_types=1);

namespace Hypervel\Sentry\Features\Storage;

use Closure;
use Hypervel\Filesystem\FilesystemAdapter;
use Hypervel\Http\Request;
use Hypervel\Image\Image;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

use function compact;
use function func_get_args;

trait FilesystemAdapterDecorator
{
    use CloudFilesystemDecorator;

    /**
     * Assert that the given file or directory exists.
     */
    public function assertExists(array|string $path, ?string $content = null): static
    {
        [$description, $data] = $this->getDescriptionAndDataForPathOrPaths($path);

        // Wrapped fluent assertions return the inner adapter; return this decorator
        // instead so a following chained operation remains instrumented.
        $this->withSentry(__FUNCTION__, func_get_args(), $description, $data);

        return $this;
    }

    /**
     * Assert that the given file or directory does not exist.
     */
    public function assertMissing(array|string $path): static
    {
        [$description, $data] = $this->getDescriptionAndDataForPathOrPaths($path);

        $this->withSentry(__FUNCTION__, func_get_args(), $description, $data);

        return $this;
    }

    /**
     * Assert that the given directory is empty.
     */
    public function assertDirectoryEmpty(string $path): static
    {
        $this->withSentry(__FUNCTION__, func_get_args(), $path, compact('path'));

        return $this;
    }

    /**
     * Create a streamed response for a given file.
     */
    public function response(
        string $path,
        ?string $name = null,
        array $headers = [],
        string $disposition = 'inline',
    ): StreamedResponse {
        return parent::response($path, $name, $headers, $disposition);
    }

    /**
     * Create a streamed response for serving a given file.
     */
    public function serve(Request $request, string $path, ?string $name = null, array $headers = []): Response
    {
        return parent::serve($request, $path, $name, $headers);
    }

    /**
     * Create a streamed download response for a given file.
     */
    public function download(string $path, ?string $name = null, array $headers = []): StreamedResponse
    {
        return parent::download($path, $name, $headers);
    }

    /**
     * Create an image instance from a file in storage.
     */
    public function image(string $path): Image
    {
        return parent::image($path);
    }

    /**
     * Define a custom temporary URL builder callback.
     *
     * This changes the wrapped adapter. On a cached disk, the callback persists
     * for the worker lifetime and runs on every subsequent temporary URL
     * generation for that disk.
     */
    public function buildTemporaryUrlsUsing(?Closure $callback): void
    {
        $this->wrappedAdapter()->buildTemporaryUrlsUsing($callback);
    }

    /**
     * Define a custom temporary upload URL builder callback.
     *
     * This changes the wrapped adapter. On a cached disk, the callback persists
     * for the worker lifetime and runs on every subsequent temporary upload URL
     * generation for that disk.
     */
    public function buildTemporaryUploadUrlsUsing(?Closure $callback): void
    {
        $this->wrappedAdapter()->buildTemporaryUploadUrlsUsing($callback);
    }

    /**
     * Get the wrapped filesystem adapter.
     */
    private function wrappedAdapter(): FilesystemAdapter
    {
        /** @var FilesystemAdapter $filesystem */
        $filesystem = $this->filesystem;

        return $filesystem;
    }
}
