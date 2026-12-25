<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Hypervel\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Throwable;

use function hash;

class IncomingExceptionEntry extends IncomingEntry
{
    /**
     * Create a new incoming entry instance.
     *
     * @param Throwable $exception the underlying exception instance
     * @param array<array-key, mixed> $content
     */
    public function __construct(
        public Throwable $exception,
        array $content
    ) {
        parent::__construct($content);
    }

    /**
     * Determine if the incoming entry is a reportable exception.
     */
    public function isReportableException(): bool
    {
        return app(ExceptionHandlerContract::class)->shouldReport($this->exception);
    }

    /**
     * Determine if the incoming entry is an exception.
     */
    public function isException(): bool
    {
        return true;
    }

    /**
     * Calculate the family look-up hash for the incoming entry.
     */
    public function familyHash(): string
    {
        // @phpstan-ignore offsetAccess.notFound (an incoming entry's content is an array until the repository stores it), offsetAccess.notFound (an incoming entry's content is an array until the repository stores it)
        return hash('xxh128', $this->content['file'] . $this->content['line']);
    }
}
