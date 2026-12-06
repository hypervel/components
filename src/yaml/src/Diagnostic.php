<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Parsing\LineCounter;

use function intdiv;
use function max;
use function mb_strcut;
use function mb_strlen;
use function ord;
use function str_repeat;
use function str_replace;
use function strcspn;
use function strrpos;
use function substr;

readonly class Diagnostic
{
    private const int EXCERPT_BYTES = 160;

    /**
     * Create a new diagnostic.
     *
     * @param null|array{int, int} $range UTF-8 byte offsets with an exclusive end
     */
    public function __construct(
        public string $code,
        public string $message,
        public ?array $range = null,
        public Severity $severity = Severity::Error,
        public ?Position $position = null,
        public ?Position $endPosition = null,
        public string $excerpt = '',
    ) {
    }

    /**
     * Attach positions and bounded context without retaining the source.
     */
    public function withSource(string $source, LineCounter $lineCounter): static
    {
        if ($this->range === null) {
            return $this;
        }

        [$offset, $end] = $this->range;
        $position = $lineCounter->positionAt($source, $offset);
        $endPosition = $lineCounter->positionAt($source, $end);
        $start = max(0, $offset - intdiv(self::EXCERPT_BYTES, 2));

        while ($start < $offset && (ord($source[$start]) & 0xC0) === 0x80) {
            ++$start;
        }

        $before = substr($source, $start, $offset - $start);
        $lineFeed = strrpos($before, "\n");
        $carriageReturn = strrpos($before, "\r");
        $lastBreak = max($lineFeed === false ? -1 : $lineFeed, $carriageReturn === false ? -1 : $carriageReturn);

        if ($lastBreak >= 0) {
            $start += $lastBreak + 1;
        }

        $excerpt = mb_strcut($source, $start, self::EXCERPT_BYTES, 'UTF-8');
        $excerpt = substr($excerpt, 0, strcspn($excerpt, "\r\n"));
        $pointer = mb_strlen(substr($source, $start, $offset - $start), 'UTF-8');
        $excerpt = str_replace("\t", ' ', $excerpt) . "\n" . str_repeat(' ', $pointer) . '^';

        return new static($this->code, $this->message, $this->range, $this->severity, $position, $endPosition, $excerpt);
    }

    /**
     * Describe the diagnostic with its available source context.
     */
    public function describe(): string
    {
        if ($this->position === null) {
            return $this->message;
        }

        $description = "{$this->message} at line {$this->position->line}, column {$this->position->column}";

        return $this->excerpt === '' ? $description : $description . ":\n\n" . $this->excerpt;
    }
}
