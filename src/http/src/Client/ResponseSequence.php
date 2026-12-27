<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Hypervel\Support\Traits\Macroable;
use OutOfBoundsException;
use Psr\Http\Message\StreamInterface;

use function array_shift;
use function count;
use function file_get_contents;

class ResponseSequence
{
    use Macroable;

    /**
     * Indicates that invoking this sequence when it is empty should throw an exception.
     */
    protected bool $failWhenEmpty = true;

    /**
     * The response that should be returned when the sequence is empty.
     */
    protected Closure|PromiseInterface|null $emptyResponse = null;

    /**
     * Create a new response sequence.
     *
     * @param array<int, mixed> $responses
     */
    public function __construct(
        protected array $responses
    ) {
    }

    /**
     * Push a response to the sequence.
     *
     * @param null|array<array-key, mixed>|resource|StreamInterface|string $body
     * @param array<string, mixed> $headers
     * @return $this
     */
    public function push(mixed $body = null, int $status = 200, array $headers = []): static
    {
        return $this->pushResponse(
            Factory::response($body, $status, $headers)
        );
    }

    /**
     * Push a response with the given status code to the sequence.
     *
     * @param array<string, mixed> $headers
     * @return $this
     */
    public function pushStatus(int $status, array $headers = []): static
    {
        return $this->pushResponse(
            Factory::response('', $status, $headers)
        );
    }

    /**
     * Push a response with the contents of a file as the body to the sequence.
     *
     * @param array<string, mixed> $headers
     * @return $this
     */
    public function pushFile(string $filePath, int $status = 200, array $headers = []): static
    {
        $string = file_get_contents($filePath);

        return $this->pushResponse(
            // @phpstan-ignore argument.type (a missing fixture file must fail here)
            Factory::response($string, $status, $headers)
        );
    }

    /**
     * Push a connection exception to the sequence.
     *
     * @return $this
     */
    public function pushFailedConnection(?string $message = null): static
    {
        return $this->pushResponse(
            Factory::failedConnection($message)
        );
    }

    /**
     * Push a response to the sequence.
     *
     * @return $this
     */
    public function pushResponse(mixed $response): static
    {
        $this->responses[] = $response;

        return $this;
    }

    /**
     * Make the sequence return a default response when it is empty.
     *
     * @return $this
     */
    public function whenEmpty(Closure|PromiseInterface $response): static
    {
        $this->failWhenEmpty = false;
        $this->emptyResponse = $response;

        return $this;
    }

    /**
     * Make the sequence return a default response when it is empty.
     *
     * @return $this
     */
    public function dontFailWhenEmpty(): static
    {
        return $this->whenEmpty(Factory::response());
    }

    /**
     * Indicate that this sequence has depleted all of its responses.
     */
    public function isEmpty(): bool
    {
        return count($this->responses) === 0;
    }

    /**
     * Get the next response in the sequence.
     *
     * @throws OutOfBoundsException
     */
    public function __invoke(Request $request): mixed
    {
        if ($this->failWhenEmpty && $this->isEmpty()) {
            throw new OutOfBoundsException('A request was made, but the response sequence is empty.');
        }

        if (! $this->failWhenEmpty && $this->isEmpty()) {
            return value($this->emptyResponse ?? Factory::response());
        }

        $response = array_shift($this->responses);

        return $response instanceof Closure ? $response($request) : $response;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
