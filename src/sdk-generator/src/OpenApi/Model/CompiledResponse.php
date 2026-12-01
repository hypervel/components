<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

readonly class CompiledResponse
{
    /**
     * Retain one response conversion; a null status denotes undescribed successes.
     *
     * @param list<MediaSelection> $media
     * @param list<int> $bodylessStatuses
     */
    public function __construct(
        public ?ResponseStatus $status,
        public ?Response $source,
        public array $media,
        public ResponseValue $value,
        public array $bodylessStatuses = [],
    ) {
    }
}
