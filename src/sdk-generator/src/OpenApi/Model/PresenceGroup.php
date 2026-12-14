<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourcePointer;

use function array_intersect_key;
use function array_slice;

readonly class PresenceGroup
{
    /**
     * Retain conditional presence without introducing alternative value conversions.
     *
     * @param 'anyOf'|'oneOf' $kind
     * @param non-empty-list<array<array-key, SourcePointer>> $alternatives
     */
    public function __construct(public Schema $schema, public string $kind, public array $alternatives)
    {
    }

    /**
     * Return names required by every alternative with their original requirement locations.
     *
     * @return array<array-key, SourcePointer>
     */
    public function required(): array
    {
        return array_intersect_key($this->alternatives[0], ...array_slice($this->alternatives, 1));
    }
}
