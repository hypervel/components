<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Options;

use Closure;
use Hypervel\Yaml\Enums\BlockStyle;
use Hypervel\Yaml\Enums\CollectionStyle;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Nodes\Pair;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;

readonly class DumpOptions
{
    /**
     * Configure document formatting without retaining per-emission state.
     *
     * @param null|Closure(string): string $commentFormatter
     * @param bool|Closure(Pair, Pair): int $sortMapEntries
     */
    public function __construct(
        public int $indent = 2,
        public int $lineWidth = 80,
        public int $minContentWidth = 20,
        public bool $indentSequences = true,
        public CollectionStyle $collectionStyle = CollectionStyle::Preserve,
        public ScalarStyle $defaultStringStyle = ScalarStyle::Plain,
        public ?ScalarStyle $defaultKeyStyle = null,
        public bool|BlockStyle $blockQuote = true,
        public ?bool $singleQuote = null,
        public bool $doubleQuotedAsJson = false,
        public int $doubleQuotedMinMultilineLength = 40,
        public bool $flowCollectionPadding = true,
        public bool $trailingComma = false,
        public string $trueString = 'true',
        public string $falseString = 'false',
        public string $nullString = 'null',
        public bool $simpleKeys = false,
        public ?bool $directives = null,
        public ?Closure $commentFormatter = null,
        public bool|Closure $sortMapEntries = false,
        public bool $verifyAliasOrder = true,
        public int $maxDepth = Yaml::DEFAULT_MAX_DEPTH,
    ) {
        if ($indent < 1) {
            throw new InvalidArgumentException('The indentation must be at least one space.');
        }

        if ($lineWidth < 0 || $minContentWidth < 0 || $doubleQuotedMinMultilineLength < 0) {
            throw new InvalidArgumentException('Formatting widths and thresholds cannot be negative.');
        }

        if ($maxDepth < 1) {
            throw new InvalidArgumentException('The maximum emission depth must be at least one.');
        }
    }
}
