<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Serialization;

use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Nodes\Collection;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Schema;
use LogicException;

class StringifyContext
{
    public string $indent = '';

    public int $blockIndentStep;

    public ?int $indentAtStart = null;

    public bool $implicitKey = false;

    public bool $inFlow = false;

    public bool $commentConsumed = false;

    public bool $chompKeep = false;

    public bool $hasProperties = false;

    public bool $atKey = false;

    public bool $nativeKey = false;

    public int $depth = 1;

    /**
     * Hold branch-local formatting alongside shared immutable options and schema.
     */
    public function __construct(
        public readonly Schema $schema,
        public readonly DumpOptions $options = new DumpOptions,
        private readonly ?Stringifier $stringifier = null,
    ) {
        $this->blockIndentStep = $options->indent;
    }

    /**
     * Format text without changing its value under the selected schemas.
     */
    public function string(
        string $value,
        ?ScalarStyle $style = null,
        ?string $comment = null,
    ): string {
        return StringFormatter::format($value, $this, $style, $this->nativeKey ? null : $comment);
    }

    /**
     * Format collection contents within the current document's anchor scope.
     */
    public function collection(Collection $node): string
    {
        if ($this->stringifier === null) {
            throw new LogicException('Collection formatting requires a document emission context.');
        }

        return $this->stringifier->collection($node, $this);
    }

    /**
     * Format comment lines while retaining intentional blank lines.
     */
    public function comment(string $value): string
    {
        return StringFormatter::comment($value, $this->options);
    }
}
