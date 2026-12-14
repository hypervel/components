<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Options;

use Closure;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Nodes\Anchors;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;

readonly class CreateOptions
{
    /**
     * Configure native construction without storing per-operation graph state.
     *
     * @param null|Closure(mixed, mixed, list<mixed>): mixed $replacer
     */
    public function __construct(
        public Version $version = Version::Yaml12,
        public ?Schema $schema = null,
        public bool $aliasDuplicateObjects = true,
        public string $anchorPrefix = 'a',
        public ?string $tag = null,
        public ?bool $flow = null,
        public ?Closure $replacer = null,
        public int $maxDepth = Yaml::DEFAULT_MAX_DEPTH,
        public ?int $maxNodes = null,
    ) {
        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum node depth must be at least one.');
        }

        if ($maxNodes !== null && $maxNodes < 0) {
            throw new InvalidArgumentException('The maximum node count cannot be negative.');
        }

        Anchors::validateName($anchorPrefix);
    }
}
