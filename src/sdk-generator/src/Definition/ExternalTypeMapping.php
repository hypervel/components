<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Definition;

readonly class ExternalTypeMapping
{
    /**
     * Hold a bidirectional external mapping without retaining its builder.
     *
     * @param class-string $class
     * @param list<string> $packages
     */
    public function __construct(
        public string $class,
        public ExternalMethod $hydrator,
        public ExternalMethod $serializer,
        public bool $staticSerializer,
        public array $packages,
    ) {
    }
}
