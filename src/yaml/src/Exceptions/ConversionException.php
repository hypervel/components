<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Exceptions;

use RuntimeException;
use Throwable;

class ConversionException extends RuntimeException
{
    /**
     * Create a conversion exception with its available source range.
     *
     * @param null|array{int, int} $range UTF-8 byte offsets with an exclusive end
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?array $range = null,
        private readonly ?string $baseMessage = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Create a conversion exception whose message includes the start byte offset when a range is present.
     *
     * @internal
     *
     * @param null|array{int, int} $range UTF-8 byte offsets with an exclusive end
     */
    public static function atRange(string $message, ?array $range = null, int $code = 0, ?Throwable $previous = null): self
    {
        return new self(
            $range === null ? $message : "{$message} At byte offset {$range[0]}.",
            $code,
            $previous,
            $range,
            $message,
        );
    }

    /**
     * Return a copy with a translated source range and matching byte offset message.
     *
     * @internal
     *
     * @param array{int, int} $range UTF-8 byte offsets with an exclusive end
     */
    public function withRange(array $range): self
    {
        if ($this->baseMessage !== null) {
            return self::atRange($this->baseMessage, $range, $this->getCode(), $this);
        }

        return new self($this->getMessage(), $this->getCode(), $this, $range);
    }
}
