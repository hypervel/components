<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use ArrayAccess;
use Closure;
use Generator;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\TransferStats;
use Hypervel\Http\Client\Concerns\DeterminesStatusCode;
use Hypervel\Http\StreamWrapper;
use Hypervel\Support\Collection;
use Hypervel\Support\Fluent;
use Hypervel\Support\Json;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Traits\Tappable;
use InvalidArgumentException;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Stringable;

use function is_callable;
use function is_null;
use function json_decode;
use function json_last_error;
use function trim;

/**
 * @implements ArrayAccess<array-key, mixed>
 * @mixin ResponseInterface
 */
class Response implements ArrayAccess, Stringable
{
    use DeterminesStatusCode, Tappable, Macroable {
        __call as macroCall;
    }

    /**
     * The decoded JSON response.
     */
    protected mixed $decoded = null;

    /**
     * Indicates if the JSON response has been decoded.
     */
    protected bool $decodedJson = false;

    /**
     * The flags that were used when decoding the JSON response.
     *
     * @var int-mask<JSON_BIGINT_AS_STRING, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR>
     */
    protected int $decodingFlags = 0;

    /**
     * The custom decode callback.
     */
    protected ?Closure $decodeUsing = null;

    /**
     * The request cookies.
     */
    public ?CookieJar $cookies = null;

    /**
     * The transfer stats for the request.
     */
    public ?TransferStats $transferStats = null;

    /**
     * The length at which request exceptions will be truncated.
     */
    protected false|int|null $truncateExceptionsAt = null;

    /**
     * The flags passed to `json_decode` by default.
     *
     * Setting this during request handling affects JSON decoding in every concurrent and subsequent
     * request on that worker.
     *
     * @var int-mask<JSON_BIGINT_AS_STRING, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR>
     */
    public static int $defaultJsonDecodingFlags = 0;

    /**
     * Create a new response instance.
     */
    public function __construct(protected ResponseInterface $response)
    {
    }

    /**
     * Get the body of the response.
     */
    public function body(): string
    {
        return (string) $this->response->getBody();
    }

    /**
     * Read lines from the current response body position without rewinding.
     *
     * @return Generator<int, string, void, void>
     */
    public function lines(): Generator
    {
        yield from LineReader::lines($this->response->getBody());
    }

    /**
     * Decode non-empty JSON lines from the current response body position.
     *
     * @param null|int-mask<JSON_BIGINT_AS_STRING, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR> $flags
     * @return Generator<int, mixed, void, void>
     */
    public function jsonLines(?int $flags = null): Generator
    {
        $flags ??= self::$defaultJsonDecodingFlags;

        foreach ($this->lines() as $line) {
            if (trim($line, " \t\r\n") !== '') {
                yield Json::decode($line, flags: $flags);
            }
        }
    }

    /**
     * Get the decoded JSON body of the response as an array or scalar value.
     *
     * @param null|int-mask<JSON_BIGINT_AS_STRING, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR> $flags
     */
    public function json(?string $key = null, mixed $default = null, ?int $flags = null): mixed
    {
        $flags = $this->decodeUsing instanceof Closure
            ? 0
            : ($flags ?? self::$defaultJsonDecodingFlags);

        if (! $this->decodedJson || $this->decodingFlags !== $flags) {
            $this->decoded = $this->decode($this->body(), flags: $flags);
            $this->decodingFlags = $flags;
            $this->decodedJson = true;
        }

        if (is_null($key)) {
            return $this->decoded;
        }

        return data_get($this->decoded, $key, $default);
    }

    /**
     * Get the decoded JSON body of the response as an object.
     *
     *  Example:
     *  If the response body is:
     *  [
     *      {"id": 1, "name": "John"},
     *      {"id": 2, "name": "Jane"}
     *  ]
     *
     *  This method will return an array of objects. Scalar JSON values remain
     *  their decoded scalar type.
     *
     * @param null|int-mask<JSON_BIGINT_AS_STRING, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR> $flags
     */
    public function object(?int $flags = null): mixed
    {
        return $this->decode(
            $this->body(),
            true,
            $this->decodeUsing instanceof Closure ? 0 : ($flags ?? self::$defaultJsonDecodingFlags)
        );
    }

    /**
     * Set a custom decode callback.
     *
     * The callback will be invoked with the following parameters:
     * - string $body: The raw response body.
     * - bool   $asObject: Whether JSON objects should be decoded as objects.
     *
     * @return $this
     */
    public function decodeUsing(?Closure $callback): static
    {
        $this->decodeUsing = $callback;
        $this->decoded = null;
        $this->decodedJson = false;
        $this->decodingFlags = 0;

        return $this;
    }

    /**
     * Decode the given response body.
     *
     * @param int-mask<JSON_BIGINT_AS_STRING, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR> $flags
     */
    protected function decode(string $body, bool $asObject = false, int $flags = 0): mixed
    {
        if ($this->decodeUsing instanceof Closure) {
            return ($this->decodeUsing)($body, $asObject);
        }

        return json_decode($body, ! $asObject, flags: $flags);
    }

    /**
     * Get the decoded JSON body of the response as a collection.
     *
     * @param null|int-mask<JSON_BIGINT_AS_STRING, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR> $flags
     * @return Collection<array-key, mixed>
     */
    public function collect(?string $key = null, ?int $flags = null): Collection
    {
        return new Collection($this->json($key, flags: $flags));
    }

    /**
     * Get the decoded JSON body of the response as a fluent object.
     *
     * @param null|int-mask<JSON_BIGINT_AS_STRING, JSON_INVALID_UTF8_IGNORE, JSON_INVALID_UTF8_SUBSTITUTE, JSON_OBJECT_AS_ARRAY, JSON_THROW_ON_ERROR> $flags
     * @return Fluent<array-key, mixed>
     */
    public function fluent(?string $key = null, ?int $flags = null): Fluent
    {
        return new Fluent((array) $this->json($key, flags: $flags));
    }

    /**
     * Get the body of the response as a PHP resource.
     *
     * @return resource
     *
     * @throws InvalidArgumentException
     */
    public function resource(): mixed
    {
        return StreamWrapper::getResource($this->response->getBody());
    }

    /**
     * Get a header from the response.
     */
    public function header(string $header): string
    {
        return $this->response->getHeaderLine($header);
    }

    /**
     * Get the headers from the response.
     *
     * @return array<array-key, array<array-key, string>>
     */
    public function headers(): array
    {
        return $this->response->getHeaders();
    }

    /**
     * Get the status code of the response.
     */
    public function status(): int
    {
        return (int) $this->response->getStatusCode();
    }

    /**
     * Get the reason phrase of the response.
     */
    public function reason(): string
    {
        return $this->response->getReasonPhrase();
    }

    /**
     * Get the effective URI of the response.
     */
    public function effectiveUri(): ?UriInterface
    {
        return $this->transferStats?->getEffectiveUri();
    }

    /**
     * Determine if the request was successful.
     */
    public function successful(): bool
    {
        return $this->status() >= 200 && $this->status() < 300;
    }

    /**
     * Determine if the response was a redirect.
     */
    public function redirect(): bool
    {
        return $this->status() >= 300 && $this->status() < 400;
    }

    /**
     * Determine if the response indicates a client or server error occurred.
     */
    public function failed(): bool
    {
        return $this->serverError() || $this->clientError();
    }

    /**
     * Determine if the response indicates a client error occurred.
     */
    public function clientError(): bool
    {
        return $this->status() >= 400 && $this->status() < 500;
    }

    /**
     * Determine if the response indicates a server error occurred.
     */
    public function serverError(): bool
    {
        return $this->status() >= 500;
    }

    /**
     * Execute the given callback if there was a server or client error.
     *
     * @return $this
     */
    public function onError(callable $callback): static
    {
        if ($this->failed()) {
            $callback($this);
        }

        return $this;
    }

    /**
     * Get the response cookies.
     */
    public function cookies(): ?CookieJar
    {
        return $this->cookies;
    }

    /**
     * Get the handler stats of the response.
     *
     * @return array<string, mixed>
     */
    public function handlerStats(): array
    {
        return $this->transferStats?->getHandlerStats() ?? [];
    }

    /**
     * Close the stream and any underlying resources.
     *
     * @return $this
     */
    public function close(): static
    {
        $this->response->getBody()->close();

        return $this;
    }

    /**
     * Get the underlying PSR response for the response.
     */
    public function toPsrResponse(): ResponseInterface
    {
        return $this->response;
    }

    /**
     * Create an exception if a server or client error occurred.
     */
    public function toException(): ?RequestException
    {
        if ($this->failed()) {
            return $this->newRequestException();
        }

        return null;
    }

    /**
     * Create a new request exception for the response.
     */
    protected function newRequestException(): RequestException
    {
        return new RequestException($this, $this->truncateExceptionsAt);
    }

    /**
     * Throw an exception if a server or client error occurred.
     *
     * @param null|(callable(Response, RequestException): mixed) $callback
     * @return $this
     *
     * @throws RequestException
     */
    public function throw(?callable $callback = null): static
    {
        if ($this->failed()) {
            throw tap($this->newRequestException(), function ($exception) use ($callback) {
                if ($callback) {
                    $callback($this, $exception);
                }
            });
        }

        return $this;
    }

    /**
     * Throw an exception if a server or client error occurred and the given condition evaluates to true.
     *
     * @param null|(callable(Response, RequestException): mixed) $callback
     * @return $this
     *
     * @throws RequestException
     */
    public function throwIf(bool|Closure $condition, ?callable $callback = null): static
    {
        return value($condition, $this) ? $this->throw($callback) : $this;
    }

    /**
     * Throw an exception if a server or client error occurred and the given condition evaluates to false.
     *
     * @param null|(callable(Response, RequestException): mixed) $callback
     * @return $this
     *
     * @throws RequestException
     */
    public function throwUnless(bool|Closure $condition, ?callable $callback = null): static
    {
        return $this->throwIf(! value($condition, $this), $callback);
    }

    /**
     * Throw an exception if the response status code matches the given code.
     *
     * @return $this
     *
     * @throws RequestException
     */
    public function throwIfStatus(int|callable $statusCode): static
    {
        if (is_callable($statusCode)
            && $statusCode($this->status(), $this)) {
            throw $this->newRequestException();
        }

        return $this->status() === $statusCode ? throw $this->newRequestException() : $this;
    }

    /**
     * Throw an exception unless the response status code matches the given code.
     *
     * @return $this
     *
     * @throws RequestException
     */
    public function throwUnlessStatus(int|callable $statusCode): static
    {
        if (is_callable($statusCode)) {
            return $statusCode($this->status(), $this) ? $this : throw $this->newRequestException();
        }

        return $this->status() === $statusCode ? $this : throw $this->newRequestException();
    }

    /**
     * Throw an exception if the response status code is a 4xx level code.
     *
     * @return $this
     *
     * @throws RequestException
     */
    public function throwIfClientError(): static
    {
        return $this->clientError() ? $this->throw() : $this;
    }

    /**
     * Throw an exception if the response status code is a 5xx level code.
     *
     * @return $this
     *
     * @throws RequestException
     */
    public function throwIfServerError(): static
    {
        return $this->serverError() ? $this->throw() : $this;
    }

    /**
     * Indicate that request exceptions should be truncated to the given length.
     *
     * @return $this
     */
    public function truncateExceptionsAt(int $length): static
    {
        $this->truncateExceptionsAt = $length;

        return $this;
    }

    /**
     * Indicate that request exceptions should not be truncated.
     *
     * @return $this
     */
    public function dontTruncateExceptions(): static
    {
        $this->truncateExceptionsAt = false;

        return $this;
    }

    /**
     * Dump the content from the response.
     *
     * @return $this
     */
    public function dump(?string $key = null): static
    {
        $content = $this->body();

        $json = json_decode($content);

        if (json_last_error() === JSON_ERROR_NONE) {
            $content = $json;
        }

        if ($request = $this->transferStats?->getRequest()) {
            dump('"' . $request->getMethod() . ' ' . $request->getUri() . '" ' . $this->status());
        }

        dump(is_null($key) ? $content : data_get($content, $key));

        return $this;
    }

    /**
     * Dump the content from the response and end the script.
     */
    public function dd(?string $key = null): never
    {
        $this->dump($key);

        exit(1);
    }

    /**
     * Dump the headers from the response.
     *
     * @return $this
     */
    public function dumpHeaders(): static
    {
        dump($this->headers());

        return $this;
    }

    /**
     * Dump the headers from the response and end the script.
     */
    public function ddHeaders(): never
    {
        $this->dumpHeaders();

        exit(1);
    }

    /**
     * Determine if the given offset exists.
     *
     * @param array-key $offset
     */
    public function offsetExists($offset): bool
    {
        return isset($this->json()[$offset]);
    }

    /**
     * Get the value for a given offset.
     *
     * @param array-key $offset
     */
    public function offsetGet($offset): mixed
    {
        return $this->json()[$offset];
    }

    /**
     * Set the value at the given offset.
     *
     * @param array-key $offset
     *
     * @throws LogicException
     */
    public function offsetSet($offset, mixed $value): void
    {
        throw new LogicException('Response data may not be mutated using array access.');
    }

    /**
     * Unset the value at the given offset.
     *
     * @param array-key $offset
     *
     * @throws LogicException
     */
    public function offsetUnset($offset): void
    {
        throw new LogicException('Response data may not be mutated using array access.');
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        self::$defaultJsonDecodingFlags = 0;
        static::flushMacros();
    }

    /**
     * Get the body of the response.
     */
    public function __toString(): string
    {
        return $this->body();
    }

    /**
     * Dynamically proxy other methods to the underlying response.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return static::hasMacro($method)
            ? $this->macroCall($method, $parameters)
            : $this->response->{$method}(...$parameters);
    }
}
