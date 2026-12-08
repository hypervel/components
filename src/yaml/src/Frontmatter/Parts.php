<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Frontmatter;

use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Exceptions\ConversionException;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Frontmatter;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\LineCounter;
use Hypervel\Yaml\Position;
use Hypervel\Yaml\Yaml;
use InvalidArgumentException;
use LogicException;

use function assert;
use function is_array;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function strlen;
use function substr;
use function substr_replace;

readonly class Parts
{
    /**
     * Create a source-backed frontmatter split result.
     */
    public function __construct(
        private string $source,
        public Delimiters $delimiters,
        public ?int $yamlStartLine,
        public ?int $yamlStartOffset,
        public ?int $yamlEndOffset,
        public int $bodyStartLine,
        public int $bodyStartOffset,
    ) {
    }

    /**
     * Determine whether the source contains a closed frontmatter block.
     */
    public function hasFrontmatter(): bool
    {
        return $this->yamlStartOffset !== null;
    }

    /**
     * Return the raw YAML header bytes, or null when no frontmatter is present.
     */
    public function rawYaml(): ?string
    {
        if ($this->yamlStartOffset === null || $this->yamlEndOffset === null) {
            return null;
        }

        return substr($this->source, $this->yamlStartOffset, $this->yamlEndOffset - $this->yamlStartOffset);
    }

    /**
     * Return the exact body bytes following the frontmatter block.
     */
    public function body(): string
    {
        return $this->bodyStartOffset === 0 ? $this->source : substr($this->source, $this->bodyStartOffset);
    }

    /**
     * Parse the header mapping into native PHP values.
     *
     * @return array<array-key, mixed>
     */
    public function metadata(?ParseOptions $options = null, ?ConversionOptions $conversion = null): array
    {
        if ($conversion !== null && ! $conversion->associative) {
            throw new InvalidArgumentException('Frontmatter metadata conversion requires associative arrays; use Parts::parseDocument()->toNative() for object conversion.');
        }

        if ($this->yamlStartOffset === null || $this->yamlEndOffset === null) {
            return [];
        }

        if ($this->yamlStartOffset === $this->yamlEndOffset) {
            return [];
        }

        $document = $this->parseDocument($options);
        assert($document !== null);

        // Validate YAML diagnostics before root classification so syntax errors on implicit-null roots survive.
        if ($document->errors !== []) {
            throw new ParseException($this->hostDiagnostic($document->errors[0]));
        }

        $root = $document->value;

        if ($root instanceof Scalar && $root->value === null && $root->source === '' && $root->tag === null && $root->anchor === null) {
            return [];
        }

        if (! $root instanceof Mapping || $root instanceof Set) {
            $range = $root->range === null ? [0, $this->yamlEndOffset - $this->yamlStartOffset] : [$root->range[0], $root->range[1]];
            $diagnostic = new Diagnostic('NON_MAPPING_ROOT', 'Frontmatter metadata must be a YAML mapping.', $range);

            throw new ParseException($this->hostDiagnostic($diagnostic));
        }

        try {
            $native = $document->toNative($conversion);
        } catch (ConversionException $exception) {
            if ($exception->range === null) {
                throw $exception;
            }

            throw new ConversionException(
                $exception->getMessage(),
                $exception->getCode(),
                $exception,
                [$exception->range[0] + $this->yamlStartOffset, $exception->range[1] + $this->yamlStartOffset],
            );
        }

        if (! is_array($native)) {
            throw new ConversionException(
                'Frontmatter metadata must convert to an array; use Parts::parseDocument()->toNative() for non-array root revivers.',
                range: [$this->yamlStartOffset, $this->yamlEndOffset],
            );
        }

        return $native;
    }

    /**
     * Parse the header into an editable YAML document with header-relative ranges, or null when absent.
     */
    public function parseDocument(?ParseOptions $options = null): ?Document
    {
        if ($this->yamlStartOffset === null || $this->yamlEndOffset === null || $this->yamlStartLine === null) {
            return null;
        }

        $rawYaml = substr($this->source, $this->yamlStartOffset, $this->yamlEndOffset - $this->yamlStartOffset);

        // Prevent UTF-16/UTF-32 BOM signatures inside a UTF-8 header from triggering transcoding and shifting byte offsets.
        if (str_starts_with($rawYaml, "\x00\x00\xFE\xFF")
            || str_starts_with($rawYaml, "\xFE\xFF")
            || str_starts_with($rawYaml, "\xFF\xFE")) {
            throw new ParseException(new Diagnostic(
                'INVALID_ENCODING',
                'The frontmatter YAML must be UTF-8 without a UTF-16 or UTF-32 BOM.',
                [$this->yamlStartOffset, $this->yamlEndOffset],
                position: new Position($this->yamlStartLine, 1, 1),
            ));
        }

        try {
            return Yaml::parseDocument($rawYaml, $options);
        } catch (ParseException $exception) {
            if ($exception->diagnostic->code === 'INVALID_ENCODING' && $exception->diagnostic->range === null) {
                throw new ParseException(new Diagnostic(
                    $exception->diagnostic->code,
                    $exception->diagnostic->message,
                    [$this->yamlStartOffset, $this->yamlEndOffset],
                    $exception->diagnostic->severity,
                    new Position($this->yamlStartLine, 1, 1),
                ));
            }

            // Fatal parser aborts (such as DEPTH_LIMIT_EXCEEDED or NODE_LIMIT_EXCEEDED) return no Document, so translate to host coordinates immediately.
            throw new ParseException($this->hostDiagnostic($exception->diagnostic));
        }
    }

    /**
     * Translate a header-relative UTF-8 byte offset into the host source.
     */
    public function hostOffset(int $yamlOffset): int
    {
        if ($this->yamlStartOffset === null || $this->yamlEndOffset === null) {
            throw new LogicException('Cannot translate YAML offsets when no frontmatter header is present.');
        }

        $yamlLength = $this->yamlEndOffset - $this->yamlStartOffset;

        if ($yamlOffset < 0 || $yamlOffset > $yamlLength) {
            throw new InvalidArgumentException('The offset is outside the frontmatter YAML block.');
        }

        return $yamlOffset + $this->yamlStartOffset;
    }

    /**
     * Translate a header-relative line and column position into the host source.
     */
    public function hostPosition(Position $yamlPosition): Position
    {
        if ($this->yamlStartLine === null) {
            throw new LogicException('Cannot translate YAML positions when no frontmatter header is present.');
        }

        return new Position(
            $yamlPosition->line + $this->yamlStartLine - 1,
            $yamlPosition->column,
            $yamlPosition->utf16Column,
        );
    }

    /**
     * Translate a header-relative YAML diagnostic into host-file coordinates.
     */
    public function hostDiagnostic(Diagnostic $diagnostic): Diagnostic
    {
        if ($this->yamlStartOffset === null || $this->yamlEndOffset === null || $this->yamlStartLine === null) {
            throw new LogicException('Cannot translate YAML diagnostics when no frontmatter header is present.');
        }

        if ($diagnostic->range !== null && $diagnostic->position === null) {
            $rawYaml = substr($this->source, $this->yamlStartOffset, $this->yamlEndOffset - $this->yamlStartOffset);
            $diagnostic = $diagnostic->withSource($rawYaml, $this->headerLineCounter($rawYaml));
        }

        $range = $diagnostic->range === null
            ? null
            : [$diagnostic->range[0] + $this->yamlStartOffset, $diagnostic->range[1] + $this->yamlStartOffset];
        $lineDelta = $this->yamlStartLine - 1;
        $position = $diagnostic->position === null
            ? null
            : new Position($diagnostic->position->line + $lineDelta, $diagnostic->position->column, $diagnostic->position->utf16Column);
        $endPosition = $diagnostic->endPosition === null
            ? null
            : new Position($diagnostic->endPosition->line + $lineDelta, $diagnostic->endPosition->column, $diagnostic->endPosition->utf16Column);

        return new Diagnostic(
            $diagnostic->code,
            $diagnostic->message,
            $range,
            $diagnostic->severity,
            $position,
            $endPosition,
            $diagnostic->excerpt,
        );
    }

    /**
     * Replace the body while preserving the original frontmatter header byte-for-byte.
     */
    public function replaceBody(string $body): string
    {
        if ($this->yamlStartOffset === null) {
            return $body;
        }

        $header = substr($this->source, 0, $this->bodyStartOffset);

        if ($body === '') {
            return $header;
        }

        if (! $this->closeHasNewline()) {
            $header .= $this->headerNewline();
        }

        // Complete a lone CR framing break to CRLF so the reader does not merge it with a leading LF in the body.
        if ($body[0] === "\n" && str_ends_with($header, "\r")) {
            $header .= "\n";
        }

        return $header . $body;
    }

    /**
     * Replace or insert the frontmatter header while preserving the body byte-for-byte.
     *
     * @param array<array-key, mixed>|Document $metadata
     */
    public function replaceMetadata(
        array|Document $metadata,
        ?DumpOptions $options = null,
        ?CreateOptions $creation = null,
    ): string {
        $hasBom = str_starts_with($this->source, "\xEF\xBB\xBF");

        if ($this->yamlStartOffset === null) {
            $header = Frontmatter::dump($metadata, '', $options, $creation, $this->delimiters, "\n");

            return $hasBom
                ? substr_replace($this->source, "\xEF\xBB\xBF" . $header, 0, 3)
                : $header . $this->source;
        }

        $newline = $this->headerNewline();
        $header = Frontmatter::dump($metadata, '', $options, $creation, $this->delimiters, $newline);
        $hasBody = $this->bodyStartOffset < strlen($this->source);

        if (! $hasBody && ! $this->closeHasNewline()) {
            $header = substr($header, 0, -strlen($newline));
        } elseif ($hasBody && $newline === "\r" && $this->source[$this->bodyStartOffset] === "\n") {
            // Complete a lone CR framing break to CRLF so the reader does not merge it with a leading LF in the body.
            $header .= "\n";
        }

        $prefix = $hasBom ? "\xEF\xBB\xBF" . $header : $header;

        return substr_replace($this->source, $prefix, 0, $this->bodyStartOffset);
    }

    /**
     * Replace or insert raw YAML header bytes verbatim while preserving the surrounding file.
     */
    public function replaceRawYaml(string $rawYaml): string
    {
        if (Delimiters::findCloserLine($rawYaml, $this->delimiters->close) !== null) {
            throw new DumpException("The frontmatter YAML cannot contain a closing delimiter line (\"{$this->delimiters->close}\") at column zero.");
        }

        if ($this->yamlStartOffset === null || $this->yamlEndOffset === null) {
            $hasBom = str_starts_with($this->source, "\xEF\xBB\xBF");
            $yaml = $rawYaml === '' || str_ends_with($rawYaml, "\n") || str_ends_with($rawYaml, "\r")
                ? $rawYaml
                : $rawYaml . "\n";
            $header = $this->delimiters->open . "\n" . $yaml . $this->delimiters->close . "\n";

            return $hasBom
                ? substr_replace($this->source, "\xEF\xBB\xBF" . $header, 0, 3)
                : $header . $this->source;
        }

        $openPrefix = substr($this->source, 0, $this->yamlStartOffset);

        if ($rawYaml !== '' && $rawYaml[0] === "\n" && str_ends_with($openPrefix, "\r")) {
            $openPrefix .= "\n";
        }

        $yaml = $rawYaml === '' || str_ends_with($rawYaml, "\n") || str_ends_with($rawYaml, "\r")
            ? $rawYaml
            : $rawYaml . $this->headerNewline();

        return substr_replace($this->source, $openPrefix . $yaml, 0, $this->yamlEndOffset);
    }

    /**
     * Detect the line break style used by the existing opening delimiter line.
     */
    private function headerNewline(): string
    {
        assert($this->yamlStartOffset !== null);

        if ($this->yamlStartOffset >= 2 && $this->source[$this->yamlStartOffset - 2] === "\r" && $this->source[$this->yamlStartOffset - 1] === "\n") {
            return "\r\n";
        }

        return $this->source[$this->yamlStartOffset - 1] === "\r" ? "\r" : "\n";
    }

    /**
     * Determine whether the existing closing delimiter line ended with a line break.
     */
    private function closeHasNewline(): bool
    {
        if ($this->bodyStartOffset === 0) {
            return false;
        }

        $lastByte = $this->source[$this->bodyStartOffset - 1];

        return $lastByte === "\n" || $lastByte === "\r";
    }

    /**
     * Build a line counter over the header bytes only.
     */
    private function headerLineCounter(string $rawYaml): LineCounter
    {
        $counter = new LineCounter;
        $length = strlen($rawYaml);
        $offset = 0;

        while ($offset < $length) {
            $offset += strcspn($rawYaml, "\r\n", $offset);

            if ($offset >= $length) {
                break;
            }

            if ($rawYaml[$offset] === "\r" && ($rawYaml[$offset + 1] ?? '') === "\n") {
                $offset += 2;
            } else {
                ++$offset;
            }

            $counter->addNewLine($offset);
        }

        return $counter;
    }
}
