<?php

declare(strict_types=1);

namespace Hypervel\Http;

use ArrayObject;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Contracts\Support\Renderable;
use Hypervel\Support\Attributes\Unsupported;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use JsonSerializable;
use Override;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag as SymfonyResponseHeaderBag;

use function gmdate;
use function is_array;
use function is_scalar;
use function is_string;
use function json_encode;
use function json_last_error_msg;
use function time;

class Response extends SymfonyResponse implements Transient
{
    use Macroable {
        Macroable::__call as macroCall;
    }
    use Concerns\PreparesResponse;
    use ResponseTrait;

    /**
     * The pristine header bag cloned for each response.
     */
    protected static ?ResponseHeaderBag $headerPrototype = null;

    /**
     * Unix second represented by the prototype's Date header.
     */
    protected static int $headerPrototypeTimestamp = 0;

    /**
     * Create a new HTTP response.
     *
     * @param array<array-key, mixed>|SymfonyResponseHeaderBag $headers
     * @throws InvalidArgumentException
     */
    public function __construct(mixed $content = '', int $status = 200, array|SymfonyResponseHeaderBag $headers = [])
    {
        // A given header bag is used as is, keeping its cookies and computed state.
        if (is_array($headers)) {
            // HTTP dates have one-second precision, so all responses created in the
            // same second can clone one value. Caller headers are applied afterward.
            $timestamp = time();

            if (static::$headerPrototype === null) {
                static::$headerPrototype = new ResponseHeaderBag;
                static::$headerPrototypeTimestamp = $timestamp;
            } elseif (static::$headerPrototypeTimestamp !== $timestamp) {
                static::$headerPrototype->set('Date', gmdate('D, d M Y H:i:s', $timestamp) . ' GMT');
                static::$headerPrototypeTimestamp = $timestamp;
            }

            $bag = clone static::$headerPrototype;

            if ($headers !== []) {
                $bag->add($headers);
            }

            $headers = $bag;
        }

        SymfonyResponse::__construct('', $status, $headers);

        $this->setContent($content);
    }

    /**
     * Get the response content.
     */
    #[Override]
    public function getContent(): string
    {
        $content = parent::getContent();

        return $content === false ? '' : $content;
    }

    /**
     * Set the content on the response.
     *
     * @throws InvalidArgumentException
     */
    #[Override]
    public function setContent(mixed $content): static
    {
        $this->original = $content;

        // If the content is "JSONable" we will set the appropriate header and convert
        // the content to JSON. This is useful when returning something like models
        // from routes that will be automatically transformed to their JSON form.
        if ($this->shouldBeJson($content)) {
            $this->header('Content-Type', 'application/json');

            $content = $this->morphToJson($content);

            if ($content === false) {
                throw new InvalidArgumentException(json_last_error_msg());
            }
        }

        // If this content implements the "Renderable" interface then we will call the
        // render method on the object so we will avoid any "__toString" exceptions
        // that might be thrown and have their errors obscured by PHP's handling.
        elseif ($content instanceof Renderable) {
            $content = $content->render();
        }

        // Laravel gets this coercion from weak mode; reproduce it explicitly before Symfony's string setter.
        if (! is_string($content) && $content !== null
            && (is_scalar($content) || $content instanceof Stringable)) {
            $content = (string) $content;
        }

        parent::setContent($content);

        return $this;
    }

    /**
     * Determine if the given content should be turned into JSON.
     */
    protected function shouldBeJson(mixed $content): bool
    {
        return $content instanceof Arrayable
               || $content instanceof Jsonable
               || $content instanceof ArrayObject
               || $content instanceof JsonSerializable
               || is_array($content);
    }

    /**
     * Morph the given content into JSON.
     */
    protected function morphToJson(mixed $content): string|false
    {
        if ($content instanceof Jsonable) {
            return $content->toJson();
        }
        if ($content instanceof Arrayable) {
            return json_encode($content->toArray());
        }

        return json_encode($content);
    }

    /**
     * Send HTTP headers.
     *
     * @throws RuntimeException always — Swoole manages headers via its own API
     */
    #[Override]
    #[Unsupported('Return the response from your route or controller so the server can send it.')]
    public function sendHeaders(?int $statusCode = null): never
    {
        throw new RuntimeException('Response::sendHeaders() is not supported in Hypervel. Responses are emitted through Swoole\'s response API.');
    }

    /**
     * Send response content.
     *
     * @throws RuntimeException always — Swoole has no SAPI output stream
     */
    #[Override]
    #[Unsupported('Return the response from your route or controller so the server can send it.')]
    public function sendContent(): never
    {
        throw new RuntimeException('Response::sendContent() is not supported in Hypervel. Responses are emitted through Swoole\'s response API.');
    }

    /**
     * Send HTTP headers and content.
     *
     * @throws RuntimeException always — Swoole manages response emission
     */
    #[Override]
    #[Unsupported('Return the response from your route or controller so the server can send it.')]
    public function send(bool $flush = true): never
    {
        throw new RuntimeException('Response::send() is not supported in Hypervel. Responses are emitted through Swoole\'s response API.');
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();

        static::$headerPrototype = null;
        static::$headerPrototypeTimestamp = 0;
    }
}
