<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\MediaType;

use function array_any;
use function array_values;

readonly class MediaSelection
{
    /**
     * Retain one representation and the media declarations its decoder must not absorb.
     *
     * @param list<MediaType> $excluded
     * @param list<MediaType> $servedAs
     */
    public function __construct(
        public ?MediaContent $content,
        public MediaType $type,
        public array $excluded,
        public array $servedAs = [],
    ) {
    }

    /**
     * Match a provider's response header without changing the requested representation.
     */
    public function withServedAs(MediaType ...$types): self
    {
        return new self($this->content, $this->type, $this->excluded, array_values($types));
    }

    /**
     * Match the selected concrete type or raw range without falling through excluded contracts.
     */
    public function matches(MediaType $actual): bool
    {
        if (! array_any($this->servedAs ?: [$this->type], static fn (MediaType $type): bool => $type->matches($actual))
            || ($this->servedAs === [] && $this->content !== null && ! $this->content->type->matches($actual))) {
            return false;
        }

        foreach ($this->excluded as $excluded) {
            if ($excluded->matches($actual)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether generated matching needs more than base-type comparisons.
     */
    public function hasParameters(): bool
    {
        if (array_any($this->servedAs ?: [$this->type], static fn (MediaType $type): bool => $type->parameters !== [])
            || ($this->servedAs === [] && $this->content !== null && $this->content->type->parameters !== [])) {
            return true;
        }

        foreach ($this->excluded as $excluded) {
            if ($excluded->parameters !== []) {
                return true;
            }
        }

        return false;
    }
}
