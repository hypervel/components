<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Exceptions;

use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Throwable;

class InvalidOpenApiException extends GenerationException
{
    /**
     * Report an invalid source value with its original location.
     */
    public function __construct(
        string $message,
        public readonly SourcePointer $location,
        public readonly ?int $sourceLine = null,
        public readonly ?int $sourceColumn = null,
        ?Throwable $previous = null,
    ) {
        $position = $sourceLine === null ? '' : " at line {$sourceLine}, column {$sourceColumn}";

        parent::__construct("{$location}{$position}: {$message}", previous: $previous);
    }
}
