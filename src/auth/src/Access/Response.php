<?php

declare(strict_types=1);

namespace Hypervel\Auth\Access;

use Hypervel\Contracts\Support\Arrayable;
use NoDiscard;
use Stringable;

final readonly class Response implements Arrayable, Stringable
{
    public function __construct(
        private bool $allowed,
        private ?string $message = '',
        private int|string|null $code = null,
        private ?int $status = null,
    ) {
    }

    public static function allow(?string $message = null, int|string|null $code = null): self
    {
        if ($message === null && $code === null) {
            static $response = new self(true, null);

            return $response;
        }

        return new self(true, $message, $code);
    }

    public static function deny(?string $message = null, int|string|null $code = null): self
    {
        if ($message === null && $code === null) {
            static $response = new self(false, null);

            return $response;
        }

        return new self(false, $message, $code);
    }

    public static function denyWithStatus(int $status, ?string $message = null, int|string|null $code = null): self
    {
        return new self(false, $message, $code, $status);
    }

    public static function denyAsNotFound(?string $message = null, int|string|null $code = null): self
    {
        return self::denyWithStatus(404, $message, $code);
    }

    public function allowed(): bool
    {
        return $this->allowed;
    }

    public function denied(): bool
    {
        return ! $this->allowed();
    }

    public function message(): ?string
    {
        return $this->message;
    }

    public function code(): int|string|null
    {
        return $this->code;
    }

    /**
     * Throw authorization exception if response was denied.
     *
     * @throws AuthorizationException
     */
    public function authorize(): self
    {
        if ($this->denied()) {
            throw (new AuthorizationException($this->message(), $this->code()))
                ->setResponse($this)
                ->withStatus($this->status);
        }

        return $this;
    }

    #[NoDiscard]
    public function withStatus(?int $status): self
    {
        return new self($this->allowed, $this->message, $this->code, $status);
    }

    #[NoDiscard]
    public function asNotFound(): self
    {
        return $this->withStatus(404);
    }

    public function status(): ?int
    {
        return $this->status;
    }

    public function toArray(): array
    {
        return [
            'allowed' => $this->allowed(),
            'message' => $this->message(),
            'code' => $this->code(),
        ];
    }

    public function __toString(): string
    {
        return (string) $this->message();
    }
}
