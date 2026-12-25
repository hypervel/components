<?php

declare(strict_types=1);

namespace Hypervel\Http;

use ArrayObject;
use Hypervel\Contracts\Container\Transient;
use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Support\Json;
use Hypervel\Support\Traits\Macroable;
use InvalidArgumentException;
use JsonSerializable;
use Override;
use Stringable;
use Symfony\Component\HttpFoundation\JsonResponse as BaseJsonResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use TypeError;

use function get_debug_type;
use function gmdate;
use function in_array;
use function is_numeric;
use function is_string;
use function json_decode;
use function json_encode;
use function json_last_error;
use function json_last_error_msg;
use function sprintf;
use function time;

class JsonResponse extends BaseJsonResponse implements Responsable, Transient
{
    use Concerns\PreparesResponse;
    use ResponseTrait, Macroable {
        Macroable::__call as macroCall;
    }

    /**
     * The pristine header bag cloned for responses that add no headers of their own.
     */
    protected static ?ResponseHeaderBag $headerPrototype = null;

    /**
     * Unix second represented by the prototype's Date header.
     */
    protected static int $headerPrototypeTimestamp = 0;

    /**
     * Create a new JSON response instance.
     *
     * @param array<array-key, mixed> $headers
     */
    public function __construct(mixed $data = null, int $status = 200, array $headers = [], int $options = 0, bool $json = false)
    {
        $this->encodingOptions = $options;

        if ($json
            && ! is_string($data)
            && ! is_numeric($data)
            && ! $data instanceof Stringable
        ) {
            throw new TypeError(sprintf(
                '"%s": If $json is set to true, argument $data must be a string or object implementing __toString(), "%s" given.',
                BaseJsonResponse::class . '::__construct',
                get_debug_type($data),
            ));
        }

        // Symfony builds a ResponseHeaderBag per response, and its constructor
        // sets Cache-Control to an empty string only to parse that value back
        // out through a regex — roughly four fifths of the cost of building a
        // JSON response, for a result identical every time. Cloning a prototype
        // skips it. SymfonyResponse::__construct is called rather than
        // parent::__construct because JsonResponse's signature only accepts an
        // array of headers, while Response's also accepts a prepared bag.
        // HTTP dates have one-second precision, so all responses created in the
        // same second can clone one value. Caller headers are applied afterward.
        // The prototype also carries the JSON content type, so update() finds
        // it there and does not set it again for every response.
        $timestamp = time();

        if (static::$headerPrototype === null) {
            static::$headerPrototype = new ResponseHeaderBag;
            static::$headerPrototype->set('Content-Type', 'application/json');
            static::$headerPrototypeTimestamp = $timestamp;
        } elseif (static::$headerPrototypeTimestamp !== $timestamp) {
            static::$headerPrototype->set('Date', gmdate('D, d M Y H:i:s', $timestamp) . ' GMT');
            static::$headerPrototypeTimestamp = $timestamp;
        }

        $bag = clone static::$headerPrototype;

        if ($headers !== []) {
            $bag->add($headers);
        }

        SymfonyResponse::__construct('', $status, $bag);

        $data ??= new ArrayObject;

        $json ? $this->setJson((string) $data) : $this->setData($data);
    }

    /**
     * Create an instance from a JSON string.
     *
     * @param array<array-key, mixed> $headers
     */
    #[Override]
    public static function fromJsonString(?string $data = null, int $status = 200, array $headers = []): static
    {
        return new static($data, $status, $headers, 0, true);
    }

    /**
     * Set the JSONP callback.
     *
     * @return $this
     */
    public function withCallback(?string $callback = null): static
    {
        return $this->setCallback($callback);
    }

    /**
     * Get the decoded JSON data from the response.
     */
    public function getData(bool $assoc = false, int $depth = Json::MAXIMUM_NESTING_DEPTH + 1): mixed
    {
        // @phpstan-ignore argument.type (json_decode rejects a depth below one)
        return json_decode($this->data, $assoc, $depth);
    }

    /**
     * Set the data to be sent as JSON.
     *
     * @throws InvalidArgumentException
     */
    #[Override]
    public function setData(mixed $data = []): static
    {
        $this->original = $data;

        // Ensure json_last_error() is cleared. Unlike Laravel, only where the encoding below may not clear
        // it: json_encode() leaves an earlier error in place under JSON_THROW_ON_ERROR, and a Jsonable
        // object may not encode anything.
        if ($data instanceof Jsonable || ($this->encodingOptions & JSON_THROW_ON_ERROR) !== 0) {
            json_decode('[]');
        }

        $this->data = match (true) {
            $data instanceof Jsonable => $data->toJson($this->encodingOptions),
            $data instanceof JsonSerializable => json_encode($data->jsonSerialize(), $this->encodingOptions),
            $data instanceof Arrayable => json_encode($data->toArray(), $this->encodingOptions),
            default => json_encode($data, $this->encodingOptions),
        };

        if (! $this->hasValidJson(json_last_error())) {
            throw new InvalidArgumentException(json_last_error_msg());
        }

        return $this->update();
    }

    /**
     * Determine if an error occurred during JSON encoding.
     */
    protected function hasValidJson(int $jsonError): bool
    {
        if ($jsonError === JSON_ERROR_NONE) {
            return true;
        }

        return $this->hasEncodingOption(JSON_PARTIAL_OUTPUT_ON_ERROR)
                    && in_array($jsonError, [
                        JSON_ERROR_RECURSION,
                        JSON_ERROR_INF_OR_NAN,
                        JSON_ERROR_UNSUPPORTED_TYPE,
                    ]);
    }

    /**
     * Set the JSON encoding options.
     */
    #[Override]
    public function setEncodingOptions(int $options): static
    {
        $this->encodingOptions = $options;

        return $this->setData($this->getData());
    }

    /**
     * Determine if a JSON encoding option is set.
     */
    public function hasEncodingOption(int $option): bool
    {
        return (bool) ($this->encodingOptions & $option);
    }

    /**
     * Create an HTTP response that represents the object.
     *
     * @param Request $request
     * @return $this
     */
    public function toResponse(mixed $request): static
    {
        return $this;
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
