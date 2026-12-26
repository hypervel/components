<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Hypervel\Yaml\Cst\Directive;
use Hypervel\Yaml\Cst\Document as DocumentToken;
use Hypervel\Yaml\Cst\DocumentEnd;
use Hypervel\Yaml\Cst\ErrorToken;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Cst\Token;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\DocumentStream;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Exceptions\DepthLimitException;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Aliases;
use Hypervel\Yaml\Nodes\Mapping;
use Hypervel\Yaml\Nodes\Node;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Nodes\Sequence;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\NullTag;

use function array_merge;
use function count;
use function json_encode;
use function serialize;
use function str_starts_with;
use function strcspn;
use function strlen;
use function substr;
use function substr_compare;

class Composer
{
    private readonly Directives $directives;

    private ?Document $document = null;

    /** @var list<Document> */
    private array $documents = [];

    /** @var list<string> */
    private array $prelude = [];

    /** @var list<Diagnostic> */
    private array $diagnostics = [];

    /** @var list<Diagnostic> */
    private array $streamDiagnostics = [];

    private bool $atDirectives = false;

    private int $nodeCount = 0;

    /**
     * Own document assembly for one normalized UTF-8 stream.
     */
    public function __construct(
        private readonly string $source,
        private readonly LineCounter $lineCounter,
        private readonly ParseOptions $options = new ParseOptions,
    ) {
        $this->directives = new Directives($options->version);
    }

    /**
     * Consume a completed syntax token without retaining its concrete syntax tree.
     */
    public function next(Token $token): void
    {
        if ($token instanceof Directive) {
            Input::validateCharacters($token->source, $token->offset, onError: $this->record(...));
            $this->directives->add($token->source, function (int $offset, string $message, bool $warning) use ($token): void {
                $this->record(new Diagnostic('BAD_DIRECTIVE', $message, [$token->offset + $offset, $token->offset + strlen($token->source)], $warning ? Severity::Warning : Severity::Error));
            });
            $this->prelude[] = $token->source;
            $this->atDirectives = true;

            return;
        }

        if ($token instanceof DocumentToken) {
            $document = $this->composeDocument($token);

            if ($this->document !== null) {
                $this->checkLineBreaks($this->document);
                $this->documents[] = $this->document;
            }

            $this->document = $document;
            $this->atDirectives = false;

            return;
        }

        if ($token instanceof DocumentEnd) {
            $standalone = $this->document === null || $this->document->directives->documentEnd || $this->atDirectives;
            $end = EndResolver::resolve(
                $token->end,
                $token->offset + strlen($token->source),
                $this->options->strict,
                $standalone ? $this->recordStreamDiagnostic(...) : $this->record(...),
            );

            if ($this->atDirectives) {
                $this->record(new Diagnostic('MISSING_CHAR', 'Directives must be followed by a document-start indicator and document.', [$token->offset, $token->offset + strlen($token->source)]));
            }

            if ($standalone) {
                foreach ($token->end as $part) {
                    if ($part->type === TokenType::Comment || $part->type === TokenType::Newline) {
                        $this->prelude[] = $part->source;
                    }
                }

                return;
            }

            $this->document->directives->documentEnd = true;
            $this->decorate($this->document, true);

            if ($end['comment'] !== '') {
                $this->document->comment = $this->document->comment === null ? $end['comment'] : $this->document->comment . "\n" . $end['comment'];
            }

            // @phpstan-ignore assign.propertyType (the range was set when the node was composed)
            $this->document->range[2] = $end['offset'];

            return;
        }

        if ($token instanceof ErrorToken) {
            $message = $token->message . ($token->source === '' ? '' : ': ' . json_encode($token->source, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $diagnostic = new Diagnostic('UNEXPECTED_TOKEN', $message, [$token->offset, $token->offset + strlen($token->source)]);

            if ($this->document !== null && ! $this->document->directives->documentEnd && ! $this->atDirectives) {
                $this->document->addDiagnostic($diagnostic);
            } else {
                $this->recordStreamDiagnostic($diagnostic);
            }

            return;
        }

        if ($token instanceof SourceToken) {
            switch ($token->type) {
                case TokenType::ByteOrderMark:
                case TokenType::Space:
                    return;
                case TokenType::Comment:
                    Input::validateCharacters($token->source, $token->offset, onError: $this->record(...));
                    $this->prelude[] = $token->source;
                    return;
                case TokenType::Newline:
                    $this->prelude[] = $token->source;
                    return;
                default:
                    break;
            }
        }

        $this->record(new Diagnostic('UNEXPECTED_TOKEN', "Unsupported {$token->type->value} token at stream level.", [$token->offset, $token->offset]));
    }

    /**
     * Finish the stream, optionally synthesizing a null document for single-document parsing.
     */
    public function end(bool $forceDocument = false): DocumentStream
    {
        $offset = strlen($this->source);

        if ($this->atDirectives) {
            $this->record(new Diagnostic('MISSING_CHAR', 'Directives must be followed by a document-start indicator and document.', [$offset, $offset]));
        }

        if ($this->document !== null) {
            if (! $this->atDirectives && ! $this->document->directives->documentEnd) {
                $this->decorate($this->document, true);
            }

            $this->checkLineBreaks($this->document);
            $this->documents[] = $this->document;
            $this->document = null;
        } elseif ($forceDocument && $this->documents === []) {
            $directives = $this->directives->forDocument();
            $schema = $this->schema($directives);
            $nodes = new NodeComposer($schema, $directives, $this->options, $this->source, nodeCount: $this->nodeCount);
            $nodes->reserve($offset, 1);
            $this->nodeCount = $nodes->nodeCount;
            $value = Scalar::fromResolved(null, new NullTag, $schema, '');
            $value->range = [$offset, $offset, $offset];
            $document = new Document($value, $schema, $directives, $this->source, $this->lineCounter);
            $document->range = [0, $offset, $offset];
            $this->decorate($document, false);
            $this->checkLineBreaks($document);
            $this->documents[] = $document;
        }

        $stream = new DocumentStream($this->documents, $this->directives->copy());
        [$comment] = $this->preludeComment();
        $stream->comment = $comment === '' ? null : $comment;

        foreach (array_merge($this->streamDiagnostics, $this->diagnostics) as $diagnostic) {
            $diagnostic = $diagnostic->withSource($this->source, $this->lineCounter);

            if ($diagnostic->severity === Severity::Error) {
                $stream->errors[] = $diagnostic;
            } else {
                $stream->warnings[] = $diagnostic;
            }
        }

        return $stream;
    }

    /**
     * Compose a document with its own directives, schema and completed alias bindings.
     */
    private function composeDocument(DocumentToken $token): Document
    {
        $directives = $this->directives->forDocument();
        $schema = $this->schema($directives);
        $nodes = new NodeComposer($schema, $directives, $this->options, $this->source, $this->record(...), $this->nodeCount);
        $properties = NodeProperties::resolve($token->start, TokenType::DocumentStart, $token->value ?? $token->end[0] ?? null, $token->offset, parentIndent: 0, startOnNewline: true, onError: $this->record(...));

        if ($properties->found !== null) {
            $directives->documentStart = true;

            if (! $properties->hasNewline && ($token->value?->type === TokenType::BlockMap || $token->value?->type === TokenType::BlockSequence)) {
                $this->record(new Diagnostic('MISSING_CHAR', 'Block collections cannot start on the document-start indicator line.', [$properties->end, $properties->end]));
            }
        } elseif ($this->atDirectives) {
            $this->record(new Diagnostic('MISSING_CHAR', 'Missing directives-end/document-start indicator.', [$token->offset, $token->offset]));
        }

        $value = $token->value === null
            ? $nodes->empty($properties->end, $token->start, $properties, 1)
            : $nodes->compose($token->value, $properties);
        $this->nodeCount = $nodes->nodeCount;
        $end = EndResolver::resolve($token->end, $value->range[2], false, $this->record(...));
        $document = new Document($value, $schema, $directives, $this->source, $this->lineCounter);
        $document->comment = $end['comment'] === '' ? null : $end['comment'];
        $document->range = $range = [$token->offset, $value->range[2], $end['offset']];
        $this->decorate($document, false);

        if ($nodes->hasAliases) {
            $this->validateAliases($document, $range);
        }

        return $document;
    }

    /**
     * Keep an explicit schema independent from the document's YAML version.
     */
    private function schema(Directives $directives): Schema
    {
        return $this->options->schema ?? ($directives->version === Version::Yaml11 ? Schema::yaml11() : Schema::core());
    }

    /**
     * Recheck alias-dependent meaning without repeating direct composition errors.
     *
     * @param array{int, int, int} $range
     */
    private function validateAliases(Document $document, array $range): void
    {
        $reported = [];

        foreach ($document->errors as $diagnostic) {
            $reported[serialize([$diagnostic->code, $diagnostic->message, $diagnostic->range])] = true;
        }

        $onError = static function (Node $node, string $message, string $code) use ($document, &$reported): void {
            $range = $node->range === null ? null : [$node->range[0], $node->range[1]];
            $identity = serialize([$code, $message, $range]);

            if (! isset($reported[$identity])) {
                $reported[$identity] = true;
                $document->addDiagnostic(new Diagnostic($code, $message, $range));
            }
        };

        try {
            $aliases = new Aliases($document->value, $this->options->maxDepth, $onError);
            $aliases->validate();
        } catch (DepthLimitException $exception) {
            $diagnostic = new Diagnostic('DEPTH_LIMIT_EXCEEDED', $exception->getMessage(), [$range[0], $range[1]]);

            throw new ParseException($diagnostic->withSource($this->source, $this->lineCounter));
        }
    }

    /**
     * Attach leading or trailing comments and pending diagnostics to their document.
     */
    private function decorate(Document $document, bool $afterDocument): void
    {
        [$comment, $afterEmptyLine] = $this->preludeComment();

        if ($comment !== '') {
            if ($afterDocument) {
                $document->comment = $document->comment === null ? $comment : $document->comment . "\n" . $comment;
            } elseif ($afterEmptyLine || $document->directives->documentStart) {
                $document->commentBefore = $comment;
            } else {
                $node = $document->value;

                if ($node instanceof Mapping && ! $node->flow && count($node) > 0) {
                    $node = $node->pairs()->current()->key;
                } elseif ($node instanceof Sequence && ! $node->flow) {
                    $node = $node->get(0) ?? $node;
                }

                $node->commentBefore = $node->commentBefore === null ? $comment : $comment . "\n" . $node->commentBefore;
            }
        }

        foreach ($this->diagnostics as $diagnostic) {
            $document->addDiagnostic($diagnostic);
        }

        $this->prelude = [];
        $this->diagnostics = [];
    }

    /**
     * Resolve prelude comments while keeping directive-line comments separate.
     *
     * @return array{string, bool}
     */
    private function preludeComment(): array
    {
        $comment = '';
        $atComment = false;
        $afterEmptyLine = false;

        for ($index = 0, $count = count($this->prelude); $index < $count; ++$index) {
            $source = $this->prelude[$index];

            if (str_starts_with($source, '#')) {
                $text = substr($source, 1);
                $comment .= ($comment === '' ? '' : ($afterEmptyLine ? "\n\n" : "\n")) . ($text === '' ? ' ' : $text);
                $atComment = true;
                $afterEmptyLine = false;
            } elseif (str_starts_with($source, '%')) {
                if (! str_starts_with($this->prelude[$index + 1] ?? '', '#')) {
                    ++$index;
                }

                $atComment = false;
            } else {
                if (! $atComment) {
                    $afterEmptyLine = true;
                }

                $atComment = false;
            }
        }

        return [$comment, $afterEmptyLine];
    }

    /**
     * Warn once when YAML 1.1 source uses characters with different line-break semantics.
     */
    private function checkLineBreaks(Document $document): void
    {
        if ($document->directives->version !== Version::Yaml11) {
            return;
        }

        // @phpstan-ignore offsetAccess.nonArray (a composed document has its range)
        [$offset, , $end] = $document->range;

        while ($offset < $end) {
            $offset += strcspn($this->source, "\xc2\xe2", $offset, $end - $offset);
            $length = 0;

            if ($offset + 2 <= $end && substr_compare($this->source, "\xc2\x85", $offset, 2) === 0) {
                $length = 2;
            } elseif ($offset + 3 <= $end && (substr_compare($this->source, "\xe2\x80\xa8", $offset, 3) === 0 || substr_compare($this->source, "\xe2\x80\xa9", $offset, 3) === 0)) {
                $length = 3;
            }

            if ($length > 0) {
                $document->addDiagnostic(new Diagnostic('BAD_LINE_BREAK', 'Literal NEL, LS and PS characters remain content under YAML 1.2 line-break rules, even in YAML 1.1 documents.', [$offset, $offset + $length], Severity::Warning));

                return;
            }

            ++$offset;
        }
    }

    /**
     * Retain a diagnostic outside any document without assigning it to the next one.
     */
    private function recordStreamDiagnostic(Diagnostic $diagnostic): void
    {
        $this->streamDiagnostics[] = $diagnostic;
    }

    /**
     * Hold diagnostics until their owning document or empty stream is known.
     */
    private function record(Diagnostic $diagnostic): void
    {
        $this->diagnostics[] = $diagnostic;
    }
}
