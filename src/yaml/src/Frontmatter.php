<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Enums\VisitAction;
use Hypervel\Yaml\Exceptions\DumpException;
use Hypervel\Yaml\Frontmatter\Delimiters;
use Hypervel\Yaml\Frontmatter\Parts;
use Hypervel\Yaml\Nodes\CreateContext;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Set;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\Directives;
use Hypervel\Yaml\Schema\Tags\CollectionTag;
use Hypervel\Yaml\Serialization\StringFormatter;
use InvalidArgumentException;

use function array_is_list;
use function count;
use function implode;
use function is_a;
use function is_array;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strspn;
use function substr;
use function substr_compare;
use function substr_count;

class Frontmatter
{
    /**
     * Split a source string into its frontmatter boundaries and body without parsing YAML.
     */
    public static function split(string $source, ?Delimiters $delimiters = null): Parts
    {
        $delimiters ??= new Delimiters;
        $bounds = self::locate($source, $delimiters->open, $delimiters->close);

        if ($bounds === null) {
            return new Parts($source, $delimiters, null, null, null, 1, 0);
        }

        $bodyStartLine = self::lineNumberAt($source, $bounds[0], $bounds[1]) + ($bounds[3] ? 1 : 0);

        return new Parts(
            $source,
            $delimiters,
            2,
            $bounds[0],
            $bounds[1],
            $bodyStartLine,
            $bounds[2],
        );
    }

    /**
     * Determine whether the source begins with a closed frontmatter block without parsing YAML.
     */
    public static function has(string $source, ?Delimiters $delimiters = null): bool
    {
        return self::locate($source, $delimiters->open ?? '---', $delimiters->close ?? '---') !== null;
    }

    /**
     * Remove a leading closed frontmatter block without parsing YAML.
     */
    public static function strip(string $source, ?Delimiters $delimiters = null): string
    {
        $bounds = self::locate($source, $delimiters->open ?? '---', $delimiters->close ?? '---');

        return $bounds === null ? $source : substr($source, $bounds[2]);
    }

    /**
     * Parse the leading frontmatter mapping into native PHP values.
     *
     * @return array<array-key, mixed>
     */
    public static function parse(
        string $source,
        ?ParseOptions $options = null,
        ?ConversionOptions $conversion = null,
        ?Delimiters $delimiters = null,
    ): array {
        return self::split($source, $delimiters)->metadata($options, $conversion);
    }

    /**
     * Emit a complete document with YAML frontmatter and body content.
     *
     * @param array<array-key, mixed>|Document $metadata
     */
    public static function dump(
        array|Document $metadata,
        string $body = '',
        ?DumpOptions $options = null,
        ?CreateOptions $creation = null,
        ?Delimiters $delimiters = null,
        string $newline = "\n",
    ): string {
        if ($newline !== "\n" && $newline !== "\r\n" && $newline !== "\r") {
            throw new InvalidArgumentException('The frontmatter newline must be LF, CRLF, or CR.');
        }

        $delimiters ??= new Delimiters;
        $dumpOptions = $options ?? new DumpOptions;
        $yaml = $metadata instanceof Document
            ? self::serializeDocument($metadata, $dumpOptions, $delimiters)
            : self::serializeArray($metadata, $dumpOptions, $creation ?? new CreateOptions, $delimiters);

        if ($yaml !== '') {
            if (str_contains($yaml, "\r")) {
                $yaml = str_replace(["\r\n", "\r"], "\n", $yaml);
            }

            if ($newline !== "\n") {
                $yaml = str_replace("\n", $newline, $yaml);
            }

            if (Delimiters::findCloserLine($yaml, $delimiters->close) !== null) {
                throw new DumpException("The frontmatter YAML cannot contain a closing delimiter line (\"{$delimiters->close}\") at column zero.");
            }
        }

        $openLine = $delimiters->open . $newline;
        $closeLine = $delimiters->close . $newline;

        if ($body !== '' && $body[0] === "\n" && $newline === "\r") {
            $closeLine .= "\n";
        }

        return $openLine . $yaml . $closeLine . $body;
    }

    /**
     * Locate header and body byte offsets without scanning past the closing delimiter.
     *
     * @return null|array{int, int, int, bool} [yamlStartOffset, yamlEndOffset, bodyStartOffset, closeHasNewline]
     */
    private static function locate(string $source, string $open, string $close): ?array
    {
        $length = strlen($source);
        $offset = str_starts_with($source, "\xEF\xBB\xBF") ? 3 : 0;
        $openLength = strlen($open);

        if ($length - $offset < $openLength || substr_compare($source, $open, $offset, $openLength) !== 0) {
            return null;
        }

        $afterOpen = $offset + $openLength;
        $afterOpen += strspn($source, " \t", $afterOpen);

        if ($afterOpen >= $length) {
            return null;
        }

        $breakCharacter = $source[$afterOpen];

        if ($breakCharacter === "\r") {
            $yamlStartOffset = $afterOpen + (($source[$afterOpen + 1] ?? '') === "\n" ? 2 : 1);
        } elseif ($breakCharacter === "\n") {
            $yamlStartOffset = $afterOpen + 1;
        } else {
            return null;
        }

        $closer = Delimiters::findCloserLine($source, $close, $yamlStartOffset);

        if ($closer === null) {
            return null;
        }

        return [$yamlStartOffset, $closer[0], $closer[1], $closer[2]];
    }

    /**
     * Compute the host 1-based line number of the closing delimiter using header bytes only.
     */
    private static function lineNumberAt(string $source, int $yamlStartOffset, int $closeOffset): int
    {
        $length = $closeOffset - $yamlStartOffset;

        if ($length === 0) {
            return 2;
        }

        $lineBreaks = substr_count($source, "\n", $yamlStartOffset, $length);
        $carriageReturns = substr_count($source, "\r", $yamlStartOffset, $length);

        if ($carriageReturns > 0) {
            $lineBreaks += $carriageReturns - substr_count($source, "\r\n", $yamlStartOffset, $length);
        }

        return 2 + $lineBreaks;
    }

    /**
     * Serialize a PHP metadata array while guaranteeing a mapping root.
     *
     * @param array<array-key, mixed> $metadata
     */
    private static function serializeArray(
        array $metadata,
        DumpOptions $dumpOptions,
        CreateOptions $createOptions,
        Delimiters $delimiters,
    ): string {
        if ($createOptions->tag !== null) {
            $document = Document::from($metadata, $createOptions);

            if (! $document->value instanceof Mapping || $document->value instanceof Set) {
                throw new DumpException('Frontmatter metadata must serialize as a YAML mapping.');
            }

            return self::serializeDocument($document, $dumpOptions, $delimiters);
        }

        $directives = new Directives($createOptions->version);

        // Apply any root replacer before checking the empty-metadata path so added entries are never discarded.
        $rootValue = $createOptions->replacer !== null ? ($createOptions->replacer)(null, $metadata, []) : $metadata;

        if ($rootValue instanceof VisitAction) {
            if ($rootValue !== VisitAction::Remove) {
                throw new InvalidArgumentException('Replacers support VisitAction::Remove, not traversal controls.');
            }

            throw new DumpException('Frontmatter metadata must serialize as a YAML mapping.');
        }

        if ($rootValue === [] && $createOptions->schema === null && ! self::emptyNeedsSerialization($directives, $dumpOptions)) {
            return '';
        }

        $schema = $createOptions->schema ?? ($createOptions->version === Version::Yaml11 ? Schema::yaml11() : Schema::core());

        if ($rootValue instanceof Node) {
            if (! $rootValue instanceof Mapping || $rootValue instanceof Set) {
                throw new DumpException('Frontmatter metadata must serialize as a YAML mapping.');
            }

            return self::serializeDocument(new Document($rootValue, $schema, $directives), $dumpOptions, $delimiters);
        }

        $forceDefaultMapTag = false;

        if (is_array($rootValue) && array_is_list($rootValue)) {
            $identified = $schema->identify($rootValue);
            $isCustomMapping = $identified instanceof CollectionTag
                && is_a($identified->nodeClass(), Mapping::class, true)
                && ! is_a($identified->nodeClass(), Set::class, true);

            if ($rootValue === [] && ! $isCustomMapping && ! self::emptyNeedsSerialization($directives, $dumpOptions)) {
                return '';
            }

            $forceDefaultMapTag = ! $isCustomMapping;
        }

        $context = new CreateContext($schema, $createOptions);
        $node = $forceDefaultMapTag
            ? $context->create($rootValue, 'tag:yaml.org,2002:map')
            : $context->create($rootValue);
        $context->finish([$node]);

        if (! $node instanceof Mapping || $node instanceof Set) {
            throw new DumpException('Frontmatter metadata must serialize as a YAML mapping.');
        }

        if ($forceDefaultMapTag) {
            // Clear the synthetic explicit mapping tag so sequential integer-keyed mappings emit cleanly without !!map.
            $node->tag = null;
        }

        if (
            count($node) === 0
            && $node->tag === null
            && $node->definition->name() === 'tag:yaml.org,2002:map'
            && ! self::emptyNeedsSerialization($directives, $dumpOptions)
        ) {
            return '';
        }

        return (new Document($node, $schema, $directives))->toYaml($dumpOptions);
    }

    /**
     * Serialize an existing YAML document as frontmatter metadata.
     */
    private static function serializeDocument(Document $document, DumpOptions $dumpOptions, Delimiters $delimiters): string
    {
        $document->throwIfInvalid();

        $root = $document->value;
        $isEmptyScalar = $root instanceof Scalar
            && $root->value === null
            && $root->source === ''
            && $root->tag === null
            && $root->anchor === null;

        if (! $isEmptyScalar && (! $root instanceof Mapping || $root instanceof Set)) {
            throw new DumpException('Frontmatter metadata must serialize as a YAML mapping.');
        }

        $directives = $document->directives->copy();

        if ($dumpOptions->directives === null) {
            if ($delimiters->close === '---' && $directives->documentStart === true) {
                $directives->documentStart = false;
            }

            if ($delimiters->close === '...' && $directives->documentEnd) {
                $directives->documentEnd = false;
            }
        }

        if ($isEmptyScalar) {
            if (self::emptyNeedsSerialization($directives, $dumpOptions)) {
                $mapping = new Mapping($document->schema);
                $mapping->commentBefore = $root->commentBefore;
                $mapping->comment = $root->comment;
                $wrapper = new Document($mapping, $document->schema, $directives);
                $wrapper->commentBefore = $document->commentBefore;
                $wrapper->comment = $document->comment;

                return $wrapper->toYaml($dumpOptions);
            }

            return self::formatCommentsOnly($document, $dumpOptions);
        }

        $copy = new Document($root, $document->schema, $directives);
        $copy->commentBefore = $document->commentBefore;
        $copy->comment = $document->comment;

        return $copy->toYaml($dumpOptions);
    }

    /**
     * Determine whether an empty frontmatter root must run through Stringifier for directives or markers.
     */
    private static function emptyNeedsSerialization(Directives $directives, DumpOptions $dumpOptions): bool
    {
        return $dumpOptions->directives === true
            || $directives->version !== Version::Yaml12
            || $directives->documentEnd
            || ($dumpOptions->directives !== false && ($directives->toYaml([]) !== '' || $directives->documentStart === true));
    }

    /**
     * Emit only preserved comments for an empty or comment-only document without synthesizing null.
     */
    private static function formatCommentsOnly(Document $document, DumpOptions $dumpOptions): string
    {
        $chunks = [];

        foreach ([$document->commentBefore, $document->value->commentBefore, $document->value->comment, $document->comment] as $comment) {
            if ($comment !== null && $comment !== '') {
                $chunks[] = StringFormatter::comment($comment, $dumpOptions);
            }
        }

        return $chunks === [] ? '' : implode("\n", $chunks) . "\n";
    }
}
