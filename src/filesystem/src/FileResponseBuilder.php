<?php

declare(strict_types=1);

namespace Hypervel\Filesystem;

use Closure;
use DateTimeImmutable;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Http\Request;
use Hypervel\ObjectPool\PoolErrorReporter;
use Hypervel\Support\Str;
use League\Flysystem\UnableToReadFile;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

use function array_key_exists;
use function basename;
use function fclose;
use function feof;
use function fread;
use function is_array;
use function is_resource;
use function is_string;
use function max;
use function mb_strlen;
use function min;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

class FileResponseBuilder
{
    private const int CHUNK_SIZE = 64 * 1024;

    /**
     * Build and stream a range-aware file response.
     *
     * @param array<string, mixed> $headers
     * @param Closure(): (false|string) $mimeType
     * @param Closure(): int $size
     * @param Closure(?int, ?int): mixed $streamResolver
     */
    public function build(
        Request $request,
        string $path,
        ?string $name,
        array $headers,
        string $disposition,
        Closure $mimeType,
        Closure $size,
        Closure $streamResolver,
    ): IterableStreamedResponse {
        $headers['Content-Type'] ??= $mimeType() ?: 'application/octet-stream';

        if (! array_key_exists('Content-Disposition', $headers)) {
            $filename = $name ?? basename($path);
            $headers['Content-Disposition'] = HeaderUtils::makeDisposition(
                $disposition,
                $filename,
                $this->fallbackName($filename),
            );
        }

        $headers['Accept-Ranges'] = $request->isMethodSafe() ? 'bytes' : 'none';

        $response = new IterableStreamedResponse([]);

        foreach ($headers as $key => $value) {
            $response->headers->set(
                $key,
                is_string($value) || is_array($value) || $value === null ? $value : (string) $value,
            );
        }

        [$start, $end, $fileSize] = $this->resolveRange($request, $response, $size);
        $remaining = $start === null || $end === null ? null : $end - $start + 1;

        // Full downloads use the supplied length to avoid an extra size request to remote storage.
        if ($remaining !== null) {
            $response->setStatusCode(206);
            $response->headers->set('Content-Range', sprintf('bytes %d-%d/%d', $start, $end, $fileSize));
            $response->headers->set('Content-Length', (string) $remaining);
        } elseif (($length = $response->headers->get('Content-Length')) !== null) {
            $remaining = (int) $length;
        }

        return $response->setChunks($this->stream(
            $streamResolver,
            $path,
            $start,
            $end,
            $remaining,
        ));
    }

    /**
     * Resolve a satisfiable single byte range for the response.
     *
     * @param Closure(): int $size
     * @return array{0: ?int, 1: ?int, 2: ?int}
     */
    private function resolveRange(Request $request, Response $response, Closure $size): array
    {
        if ($request->getMethod() !== 'GET') {
            return [null, null, null];
        }

        $range = $request->headers->get('Range');

        if ($range === null
            || ! preg_match('/^bytes=(\d*)-(\d*)$/i', $range, $matches)
            || ($matches[1] === '' && $matches[2] === '')
        ) {
            return [null, null, null];
        }

        $ifRange = $request->headers->get('If-Range');

        if ($ifRange !== null && ! $this->hasValidIfRangeHeader($response, $ifRange)) {
            return [null, null, null];
        }

        $fileSize = $size();

        return [...$this->validateRange($matches[1], $matches[2], $fileSize), $fileSize];
    }

    /**
     * Validate a syntactically valid byte range against the file size.
     *
     * @return array{int, int}
     */
    private function validateRange(string $start, string $end, int $fileSize): array
    {
        if ($start === '') {
            $suffixLength = (int) $end;

            if ($suffixLength <= 0 || $fileSize <= 0) {
                throw $this->unsatisfiableRange($fileSize);
            }

            return [max(0, $fileSize - $suffixLength), $fileSize - 1];
        }

        $rangeStart = (int) $start;

        if ($rangeStart < 0 || $rangeStart >= $fileSize) {
            throw $this->unsatisfiableRange($fileSize);
        }

        $rangeEnd = $end === '' ? $fileSize - 1 : (int) $end;

        if ($rangeStart > $rangeEnd) {
            throw $this->unsatisfiableRange($fileSize);
        }

        return [$rangeStart, min($rangeEnd, $fileSize - 1)];
    }

    /**
     * Create an unsatisfiable-range exception with the required response header.
     */
    private function unsatisfiableRange(int $fileSize): HttpException
    {
        return new HttpException(416, '', null, [
            'Content-Range' => sprintf('bytes */%d', $fileSize),
        ]);
    }

    /**
     * Determine if an If-Range validator matches the response metadata.
     */
    private function hasValidIfRangeHeader(Response $response, string $header): bool
    {
        if (str_contains(substr($header, 0, 3), '"')) {
            $etag = $response->headers->get('ETag');

            return $etag !== null
                && ! str_starts_with($header, 'W/')
                && ! str_starts_with($etag, 'W/')
                && $etag === $header;
        }

        $lastModified = $response->headers->get('Last-Modified');

        if ($lastModified === null) {
            return false;
        }

        $lastModified = DateTimeImmutable::createFromFormat(DATE_RFC2822, $lastModified);

        return $lastModified !== false
            && $lastModified->format('D, d M Y H:i:s') . ' GMT' === $header;
    }

    /**
     * Stream bytes until EOF or the declared length is reached.
     *
     * @param Closure(?int, ?int): mixed $streamResolver
     * @return iterable<string>
     */
    private function stream(
        Closure $streamResolver,
        string $path,
        ?int $start,
        ?int $end,
        ?int $remaining,
    ): iterable {
        $stream = $streamResolver($start, $end);

        if (! is_resource($stream)) {
            throw UnableToReadFile::fromLocation($path, 'The stream resolver did not return an open resource.');
        }

        $primaryException = null;

        try {
            while ($remaining === null || $remaining > 0) {
                if (feof($stream)) {
                    if ($remaining !== null) {
                        throw UnableToReadFile::fromLocation($path, 'The stream ended before the declared length was reached.');
                    }

                    return;
                }

                $length = $remaining === null ? self::CHUNK_SIZE : min(self::CHUNK_SIZE, $remaining);
                $content = fread($stream, $length);

                if ($content === false) {
                    throw UnableToReadFile::fromLocation($path, 'Unable to read from the stream.');
                }

                if ($content === '') {
                    if (! feof($stream)) {
                        throw UnableToReadFile::fromLocation($path, 'The stream returned no data before reaching end of file.');
                    }

                    continue;
                }

                yield $content;

                if ($remaining !== null) {
                    $remaining -= strlen($content);
                }
            }
        } catch (Throwable $throwable) {
            $primaryException = $throwable;

            throw $throwable;
        } finally {
            $this->closeStream($stream, $primaryException);
        }
    }

    /**
     * Close a response stream while preserving an earlier failure.
     *
     * @param resource $stream
     */
    private function closeStream(mixed $stream, ?Throwable $primaryException = null): void
    {
        if (! is_resource($stream)) {
            return;
        }

        try {
            if (! fclose($stream)) {
                throw new RuntimeException('Unable to close the file response stream.');
            }
        } catch (Throwable $closeException) {
            if ($primaryException === null) {
                throw $closeException;
            }

            PoolErrorReporter::report($closeException);
        }
    }

    /**
     * Convert a filename fallback to safe ASCII characters.
     */
    private function fallbackName(string $name): string
    {
        $fallback = str_replace('%', '', Str::ascii($name));

        return $fallback !== '' ? $fallback : str_repeat('_', mb_strlen($name));
    }
}
