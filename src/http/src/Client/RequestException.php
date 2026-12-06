<?php

declare(strict_types=1);

namespace Hypervel\Http\Client;

use GuzzleHttp\Psr7\Message;
use Hypervel\Support\Attributes\BootOnly;

use function is_int;
use function is_null;

class RequestException extends HttpClientException
{
    /**
     * The default truncation length for exception messages.
     */
    public const int DEFAULT_TRUNCATE_AT = 120;

    /**
     * The current truncation length for the exception message.
     */
    public false|int|null $truncateExceptionsAt;

    /**
     * The global truncation length for the exception message.
     */
    public static false|int $truncateAt = self::DEFAULT_TRUNCATE_AT;

    /**
     * Whether the response has been summarized in the message.
     */
    public bool $hasBeenSummarized = false;

    /**
     * Create a new exception instance.
     */
    public function __construct(
        public Response $response,
        false|int|null $truncateExceptionsAt = null,
    ) {
        $this->truncateExceptionsAt = $truncateExceptionsAt;

        parent::__construct($this->prepareMessage($response), $response->status());
    }

    /**
     * Enable truncation of request exception messages.
     *
     * The global default persists for the worker lifetime across all
     * coroutines; per-request truncation settings take precedence.
     */
    #[BootOnly]
    public static function truncate(): void
    {
        static::$truncateAt = self::DEFAULT_TRUNCATE_AT;
    }

    /**
     * Set the truncation length for request exception messages.
     *
     * The global default persists for the worker lifetime across all
     * coroutines; per-request truncation settings take precedence.
     */
    #[BootOnly]
    public static function truncateAt(int $length): void
    {
        static::$truncateAt = $length;
    }

    /**
     * Disable truncation of request exception messages.
     *
     * The global default persists for the worker lifetime across all
     * coroutines; per-request truncation settings take precedence.
     */
    #[BootOnly]
    public static function dontTruncate(): void
    {
        static::$truncateAt = false;
    }

    /**
     * Prepare the exception message and set the summarized flag.
     */
    public function report(): bool
    {
        if (! $this->hasBeenSummarized) {
            $this->message = $this->prepareMessage($this->response);

            $this->hasBeenSummarized = true;
        }

        return false;
    }

    /**
     * Prepare the exception message.
     */
    protected function prepareMessage(Response $response): string
    {
        $message = "HTTP request returned status code {$response->status()}";

        $truncateExceptionsAt = $this->truncateExceptionsAt ?? static::$truncateAt;

        $psrResponse = $response->toPsrResponse();

        $summary = null;

        if (is_int($truncateExceptionsAt)) {
            $summary = Message::bodySummary($psrResponse, $truncateExceptionsAt);
        } elseif (($body = $psrResponse->getBody())->isSeekable() && $body->isReadable()) {
            $summary = Message::toString($psrResponse);
        }

        return is_null($summary) ? $message : $message . ":\n{$summary}\n";
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$truncateAt = self::DEFAULT_TRUNCATE_AT;
    }
}
