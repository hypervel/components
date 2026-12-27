<?php

declare(strict_types=1);

namespace Hypervel\HttpServer;

use Hypervel\Contracts\Http\HasTrailers;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Server\ResponseCancellation;
use Hypervel\Support\FailureReporter;
use ReflectionProperty;
use RuntimeException;
use SplTempFileObject;
use Swoole\Coroutine\CanceledException;
use Swoole\Http\Response as SwooleResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

use function array_push;
use function compact;
use function count;
use function explode;
use function fclose;
use function feof;
use function fread;
use function fseek;
use function implode;
use function in_array;
use function is_file;
use function is_resource;
use function is_string;
use function min;
use function ob_end_clean;
use function ob_get_level;
use function ob_get_status;
use function ob_start;
use function preg_match;
use function str_contains;
use function strlen;
use function strtolower;
use function trim;
use function unlink;

class ResponseBridge
{
    /**
     * Trailer fields that cannot be emitted safely as HTTP trailers.
     *
     * @var list<string>
     */
    protected const array FORBIDDEN_TRAILER_NAMES = [
        'host',
        'content-length',
        'transfer-encoding',
        'trailer',
        'te',
        'connection',
        'keep-alive',
        'proxy-connection',
        'upgrade',
    ];

    /**
     * Send an HttpFoundation response through Swoole.
     */
    public static function send(
        Response $response,
        SwooleResponse $swooleResponse,
        string $protocol,
        bool $withBody = true,
        ?Request $request = null,
    ): void {
        if ($response instanceof BinaryFileResponse) {
            if ($response instanceof HasTrailers) {
                throw new RuntimeException('Binary file responses cannot emit trailers.');
            }

            static::sendBinaryFile($response, $swooleResponse, $withBody, $protocol, $request);

            return;
        }

        if ($withBody && $response instanceof StreamedResponse) {
            static::sendStreamedResponse($response, $swooleResponse, $protocol);

            return;
        }

        $hasTrailers = $response instanceof HasTrailers;

        if ($hasTrailers || static::class !== self::class) {
            static::announceTrailers($response);
        }

        static::sendStatusAndHeaders($response, $swooleResponse);

        if (! $withBody) {
            static::end($swooleResponse);

            return;
        }

        if ($hasTrailers) {
            static::sendTrailers($response, $swooleResponse);

            $content = (string) $response->getContent();
            static::end($swooleResponse, $content === '' ? null : $content);

            return;
        }

        static::end($swooleResponse, (string) $response->getContent());
    }

    /**
     * Send status code, headers, and cookies to Swoole.
     */
    protected static function sendStatusAndHeaders(Response $response, SwooleResponse $swooleResponse): void
    {
        if ($swooleResponse->status($response->getStatusCode()) === false) {
            throw new RuntimeException('Unable to set the response status.');
        }

        foreach ($response->headers->allPreserveCaseWithoutCookies() as $name => $values) {
            $value = count($values) === 1 ? $values[0] : $values;

            if ($swooleResponse->header((string) $name, $value) === false) {
                throw new RuntimeException('Unable to set a response header.');
            }
        }

        foreach ($response->headers->getCookies() as $cookie) {
            $method = $cookie->isRaw() ? 'rawcookie' : 'cookie';

            if ($swooleResponse->{$method}(
                $cookie->getName(),
                $cookie->getValue() ?? '',
                $cookie->getExpiresTime(),
                $cookie->getPath(),
                $cookie->getDomain() ?? '',
                $cookie->isSecure(),
                $cookie->isHttpOnly(),
                $cookie->getSameSite() ?? '',
                '',
                $cookie->isPartitioned(),
            ) === false) {
                throw new RuntimeException('Unable to set a response cookie.');
            }
        }
    }

    /**
     * Send a prepared binary file response.
     */
    protected static function sendBinaryFile(
        BinaryFileResponse $response,
        SwooleResponse $swooleResponse,
        bool $withBody,
        string $protocol,
        ?Request $request,
    ): void {
        $state = static::binaryFileState($response);
        $shouldDelete = $state['tempFileObject'] === null
            && $response->shouldDeleteFileAfterSend();
        $delegated = false;

        // maxlen is zero for both HEAD and X-Sendfile. The request's exact
        // proxy-controlled type header proves prepare() actually delegated.
        if ($shouldDelete
            && $state['trustXSendfileTypeHeader']
            && $state['maxlen'] === 0
            && $request !== null
        ) {
            $xSendfileType = $request->headers->get('X-Sendfile-Type');
            $delegated = $xSendfileType !== null && $response->headers->has($xSendfileType);
        }

        // Symfony reads full files to EOF, which can move if the file grows after preparation.
        if ($state['maxlen'] === -1 && ($length = $response->headers->get('Content-Length')) !== null) {
            $state['maxlen'] = (int) $length;
        }

        $shouldSendBody = $withBody
            && $response->isSuccessful()
            && ! $response->isEmpty()
            && $state['maxlen'] !== 0;
        $shouldDelete = $shouldDelete && ! $delegated;
        $isHttp1 = static::isHttp1($protocol);
        // HTTP/1 native sendfile queues deletion and cannot report an unlink failure.
        // TODO: Use HTTP/2 sendfile when a local read failure leaves sibling streams open.
        $shouldStream = $shouldSendBody && ($state['tempFileObject'] !== null || $shouldDelete || ! $isHttp1);
        $response->headers->remove('Transfer-Encoding');

        if ($shouldSendBody && ! $shouldStream) {
            try {
                static::sendStatusAndHeaders($response, $swooleResponse);
                static::sendFile(
                    $swooleResponse,
                    $response->getFile()->getPathname(),
                    $state['offset'],
                    $state['maxlen'],
                );
            } catch (Throwable $throwable) {
                $swooleResponse->close();
                throw $throwable;
            }

            return;
        }

        if ($shouldStream && $isHttp1) {
            $response->headers->remove('Content-Length');
        }

        $exception = null;

        try {
            static::sendStatusAndHeaders($response, $swooleResponse);

            if ($shouldStream) {
                static::streamBinaryFile($response, $swooleResponse, $state);
            }
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        $abortOnFailure = $shouldStream && $isHttp1;

        try {
            if ($exception === null) {
                static::end($swooleResponse);
            } elseif (! $abortOnFailure) {
                $swooleResponse->end();
            }
        } catch (Throwable $throwable) {
            $exception = FailureReporter::preferCancellation($exception, $throwable);
        }

        if ($abortOnFailure && $exception !== null) {
            $swooleResponse->close();
        }

        if ($shouldDelete) {
            try {
                $path = $response->getFile()->getPathname();

                if (! static::deleteBinaryFile($path) && is_file($path)) {
                    throw new RuntimeException('Unable to delete the binary response file.');
                }
            } catch (Throwable $throwable) {
                $exception = FailureReporter::preferCancellation($exception, $throwable);
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Read the prepared BinaryFileResponse state Symfony does not expose.
     *
     * @return array{
     *     tempFileObject: ?SplTempFileObject,
     *     offset: int,
     *     maxlen: int,
     *     chunkSize: positive-int,
     *     trustXSendfileTypeHeader: bool
     * }
     */
    protected static function binaryFileState(BinaryFileResponse $response): array
    {
        /** @var ?SplTempFileObject $tempFileObject */
        $tempFileObject = (new ReflectionProperty(BinaryFileResponse::class, 'tempFileObject'))
            ->getValue($response);
        /** @var int $offset */
        $offset = (new ReflectionProperty(BinaryFileResponse::class, 'offset'))->getValue($response);
        /** @var int $maxlen */
        $maxlen = (new ReflectionProperty(BinaryFileResponse::class, 'maxlen'))->getValue($response);
        /** @var positive-int $chunkSize */
        $chunkSize = (new ReflectionProperty(BinaryFileResponse::class, 'chunkSize'))->getValue($response);
        /** @var bool $trustXSendfileTypeHeader */
        $trustXSendfileTypeHeader = (new ReflectionProperty(
            BinaryFileResponse::class,
            'trustXSendfileTypeHeader',
        ))->getValue();

        return compact(
            'tempFileObject',
            'offset',
            'maxlen',
            'chunkSize',
            'trustXSendfileTypeHeader',
        );
    }

    /**
     * Stream a prepared binary response through checked bounded writes.
     *
     * @param array{
     *     tempFileObject: ?SplTempFileObject,
     *     offset: int,
     *     maxlen: int,
     *     chunkSize: positive-int,
     *     trustXSendfileTypeHeader: bool
     * } $state
     */
    protected static function streamBinaryFile(
        BinaryFileResponse $response,
        SwooleResponse $swooleResponse,
        array $state,
    ): void {
        // Return idle database sessions once before streaming chunks to the client.
        ConnectionResolver::releaseIdleConnections();

        $file = $state['tempFileObject'];
        $stream = null;
        $exception = null;

        try {
            if ($file !== null) {
                $file->rewind();
            } else {
                $stream = @fopen($response->getFile()->getPathname(), 'rb');

                if (! is_resource($stream)) {
                    throw new RuntimeException('Unable to open the binary response file.');
                }
            }

            if ($state['offset'] !== 0) {
                $result = $file !== null
                    ? $file->fseek($state['offset'])
                    : fseek($stream, $state['offset']);

                if ($result !== 0) {
                    throw new RuntimeException('Unable to seek the binary response file.');
                }
            }

            $remaining = $state['maxlen'];

            while ($remaining !== 0) {
                $eof = $file !== null ? $file->eof() : feof($stream);

                if ($eof) {
                    if ($remaining > 0) {
                        throw new RuntimeException('The binary response file ended before the prepared range was complete.');
                    }

                    break;
                }

                $length = $remaining < 0
                    ? $state['chunkSize']
                    : min($state['chunkSize'], $remaining);
                $content = $file !== null ? $file->fread($length) : fread($stream, $length);

                if ($content === false) {
                    throw new RuntimeException('Unable to read the binary response file.');
                }

                if ($content === '') {
                    $eof = $file !== null ? $file->eof() : feof($stream);

                    if (! $eof) {
                        throw new RuntimeException('The binary response file returned no data before reaching end of file.');
                    }

                    if ($remaining > 0) {
                        throw new RuntimeException('The binary response file ended before the prepared range was complete.');
                    }

                    break;
                }

                if ($swooleResponse->write($content) === false) {
                    throw new RuntimeException('Unable to write the binary response.');
                }

                if ($remaining > 0) {
                    $remaining -= strlen($content);
                }
            }
        } catch (Throwable $throwable) {
            $exception = $throwable;
        }

        if (is_resource($stream)) {
            try {
                if (! fclose($stream)) {
                    throw new RuntimeException('Unable to close the binary response file.');
                }
            } catch (Throwable $throwable) {
                $exception = FailureReporter::preferCancellation($exception, $throwable);
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Announce the trailer names known before response emission.
     */
    protected static function announceTrailers(Response $response): void
    {
        if (! $response instanceof HasTrailers) {
            return;
        }

        $names = [];

        foreach ($response->headers->all('Trailer') as $value) {
            // @phpstan-ignore argument.type (a Trailer header set to null fails on `explode()`'s parameter type)
            foreach (explode(',', $value) as $name) {
                $names[] = trim($name);
            }
        }

        array_push($names, ...$response->trailerNames());

        $normalizedNames = static::normalizeTrailerNames($names);

        if ($normalizedNames === []) {
            $response->headers->remove('Trailer');

            return;
        }

        $response->headers->set('Trailer', implode(', ', $normalizedNames));
    }

    /**
     * Send the final response trailers.
     */
    protected static function sendTrailers(HasTrailers $response, SwooleResponse $swooleResponse): void
    {
        $trailers = [];
        $seenNames = [];

        foreach ($response->trailers() as $name => $value) {
            if (! is_string($value)) {
                throw new RuntimeException('Response trailer values must be strings.');
            }

            $normalizedName = static::normalizeTrailerName((string) $name);

            if (isset($seenNames[$normalizedName])) {
                throw new RuntimeException('Response trailer names must be unique after normalization.');
            }

            if (str_contains($value, "\r") || str_contains($value, "\n")) {
                throw new RuntimeException('Response trailer values cannot contain line breaks.');
            }

            $seenNames[$normalizedName] = true;
            $trailers[$normalizedName] = $value;
        }

        foreach ($trailers as $name => $value) {
            // PHP coerces all-digit associative keys again when the normalized map is built.
            if ($swooleResponse->trailer((string) $name, $value) === false) {
                throw new RuntimeException('Unable to set a response trailer.');
            }
        }
    }

    /**
     * Normalize and validate response trailer names.
     *
     * @param array<array-key, mixed> $names
     * @return list<string>
     */
    protected static function normalizeTrailerNames(array $names): array
    {
        $normalizedNames = [];
        $seenNames = [];

        foreach ($names as $name) {
            if (! is_string($name)) {
                throw new RuntimeException('Response trailer names must be strings.');
            }

            $normalizedName = static::normalizeTrailerName($name);

            if (isset($seenNames[$normalizedName])) {
                continue;
            }

            $seenNames[$normalizedName] = true;
            $normalizedNames[] = $normalizedName;
        }

        return $normalizedNames;
    }

    /**
     * Normalize and validate one response trailer name.
     */
    protected static function normalizeTrailerName(string $name): string
    {
        if (strlen($name) > 127) {
            throw new RuntimeException('Response trailer names cannot exceed 127 bytes.');
        }

        if (preg_match("/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/D", $name) !== 1) {
            throw new RuntimeException('Response trailer names must be valid HTTP field names.');
        }

        $normalizedName = strtolower($name);

        if (in_array($normalizedName, static::FORBIDDEN_TRAILER_NAMES, true)) {
            throw new RuntimeException('The response trailer name is forbidden.');
        }

        return $normalizedName;
    }

    /**
     * Send a streamed response and finish it according to its wire protocol.
     */
    protected static function sendStreamedResponse(StreamedResponse $response, SwooleResponse $swooleResponse, string $protocol): void
    {
        // Swoole frames HTTP/1 writes as chunked, even when the length is known.
        if (static::isHttp1($protocol)) {
            $response->headers->remove('Content-Length');
        }

        $response->headers->remove('Transfer-Encoding');

        $registration = null;
        $writesSucceeded = false;
        $exception = null;

        try {
            static::announceTrailers($response);
            static::sendStatusAndHeaders($response, $swooleResponse);

            if ($response instanceof IterableStreamedResponse && $response->shouldCancelOnDisconnect()) {
                // A disconnect during controller work may precede this registration.
                if (! $swooleResponse->isWritable()) {
                    throw new CanceledException('The client disconnected before response production.');
                }

                $registration = ResponseCancellation::register($swooleResponse->fd);
            }

            $writesSucceeded = static::sendStreamedContent($response, $swooleResponse);

            if ($writesSucceeded) {
                if ($response instanceof HasTrailers) {
                    static::sendTrailers($response, $swooleResponse);
                    static::end($swooleResponse);
                } else {
                    $swooleResponse->end();
                }
            }
        } catch (Throwable $throwable) {
            $exception = $throwable;
        } finally {
            $registration?->release();
        }

        if (! $writesSucceeded || $exception !== null) {
            if (static::isHttp1($protocol)) {
                // A normal terminator would make a truncated HTTP/1 response look complete.
                $swooleResponse->close();
            } elseif (! $writesSucceeded && ! $response instanceof HasTrailers) {
                try {
                    $swooleResponse->end();
                } catch (Throwable $throwable) {
                    $exception = FailureReporter::preferCancellation($exception, $throwable);
                }
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Determine whether closing the connection can abort this response alone.
     */
    protected static function isHttp1(string $protocol): bool
    {
        return $protocol === 'HTTP/1.1' || $protocol === 'HTTP/1.0';
    }

    /**
     * Write the response content and return whether all writes succeeded.
     *
     * Retained iterables are consumed directly so a failed write stops their
     * producer. Ordinary callbacks use echo, so their output is routed through
     * a non-throwing output-buffer handler instead.
     *
     * A buffer size of 1 flushes each nonempty output operation as a single
     * write, so an echo sends its entire string at once.
     */
    protected static function sendStreamedContent(StreamedResponse $response, SwooleResponse $swooleResponse): bool
    {
        // Return idle database sessions before starting the producer, and before each write so
        // a slow client does not hold a session the producer borrowed since the previous chunk.
        ConnectionResolver::releaseIdleConnections();

        $exception = null;
        $writeFailed = false;
        $handled = false;

        if ($response instanceof IterableStreamedResponse) {
            try {
                $handled = $response->streamTo(static function (string $chunk) use ($swooleResponse, &$writeFailed): bool {
                    if ($chunk === '') {
                        return true;
                    }

                    ConnectionResolver::releaseIdleConnections();

                    if ($swooleResponse->write($chunk)) {
                        return true;
                    }

                    $writeFailed = true;

                    return false;
                });
            } catch (Throwable $throwable) {
                $handled = true;
                $exception = $throwable;
            }
        }

        if (! $handled) {
            $level = ob_get_level();

            // Throwing inside the output handler can leak the original chunk to process output.
            ob_start(static function (string $chunk) use ($swooleResponse, &$exception, &$writeFailed): string {
                if ($chunk !== '' && ! $writeFailed && $exception === null) {
                    try {
                        ConnectionResolver::releaseIdleConnections();
                        $writeFailed = ! $swooleResponse->write($chunk);
                    } catch (Throwable $throwable) {
                        $exception = $throwable;
                    }
                }

                return '';
            }, 1);

            try {
                $response->sendContent();
            } catch (Throwable $throwable) {
                $exception = FailureReporter::preferCancellation($exception, $throwable);
            } finally {
                $exception = static::restoreOutputBufferLevel($level, $exception);
            }
        }

        if ($writeFailed && $response instanceof HasTrailers && ($exception === null || ! Coroutine::causedByCancellation($exception))) {
            throw new RuntimeException('Unable to write the streamed response.', previous: $exception);
        }

        if ($exception !== null) {
            throw $exception;
        }

        return ! $writeFailed;
    }

    /**
     * Restore removable output buffers after streamed response production.
     */
    protected static function restoreOutputBufferLevel(int $level, ?Throwable $exception): ?Throwable
    {
        while (ob_get_level() > $level) {
            $status = ob_get_status();

            if (($status['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                break;
            }

            try {
                ob_end_clean();
            } catch (Throwable $throwable) { // @phpstan-ignore catch.neverThrown (ob_end_clean invokes the application's output handler)
                $exception = FailureReporter::preferCancellation($exception, $throwable);
            }
        }

        return $exception;
    }

    /**
     * Delete a binary response file.
     */
    protected static function deleteBinaryFile(string $path): bool
    {
        return @unlink($path);
    }

    /**
     * Complete a response and require native success.
     */
    protected static function end(SwooleResponse $swooleResponse, ?string $content = null): void
    {
        $ended = $content === null
            ? $swooleResponse->end()
            : $swooleResponse->end($content);

        if ($ended === false) {
            throw new RuntimeException('Unable to complete the response.');
        }
    }

    /**
     * Send a response file and require native success.
     */
    protected static function sendFile(
        SwooleResponse $swooleResponse,
        string $path,
        int $offset,
        int $maxlen,
    ): void {
        if ($swooleResponse->sendfile($path, $offset, $maxlen < 0 ? 0 : $maxlen) === false) {
            throw new RuntimeException('Unable to send the response file.');
        }
    }
}
