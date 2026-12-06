<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Closure;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Cst\Token;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;

use function in_array;
use function str_contains;
use function str_ends_with;
use function strlen;
use function substr;

class NodeProperties
{
    /**
     * Capture the properties and source boundaries preceding a node.
     */
    public function __construct(
        public int $start,
        public int $end,
        public ?SourceToken $anchor = null,
        public ?SourceToken $tag = null,
        public ?SourceToken $found = null,
        public ?SourceToken $comma = null,
        public ?SourceToken $newlineAfterProperty = null,
        public bool $spaceBefore = false,
        public bool $hasNewline = false,
        public string $comment = '',
    ) {
    }

    /**
     * Resolve properties, comments and collection indicators before a node.
     *
     * @param list<SourceToken> $tokens
     * @param null|Closure(Diagnostic): void $onError
     */
    public static function resolve(
        array $tokens,
        TokenType $indicator,
        ?Token $next,
        int $offset,
        int $parentIndent = -1,
        bool $startOnNewline = false,
        bool $flow = false,
        ?Closure $onError = null,
    ): self {
        $spaceBefore = false;
        $atNewline = $startOnNewline;
        $hasSpace = $startOnNewline;
        $comment = '';
        $commentSeparator = '';
        $hasNewline = false;
        $requiresSpace = false;
        $tab = $anchor = $tag = $newlineAfterProperty = $comma = $found = null;
        $start = null;
        $end = $offset;

        foreach ($tokens as $token) {
            if ($requiresSpace) {
                if (! in_array($token->type, [TokenType::Space, TokenType::Newline, TokenType::Comma], true)) {
                    self::report($onError, 'MISSING_CHAR', 'Tags and anchors must be separated from the next token by whitespace.', $token->offset, $token->offset);
                }

                $requiresSpace = false;
            }

            if ($tab !== null) {
                if ($atNewline && $token->type !== TokenType::Comment && $token->type !== TokenType::Newline) {
                    self::report($onError, 'TAB_AS_INDENT', 'Tabs are not allowed as indentation.', $tab->offset, $tab->offset + strlen($tab->source));
                }

                $tab = null;
            }

            $end = $token->offset + strlen($token->source);

            switch ($token->type) {
                case TokenType::Space:
                    // Flow indentation belongs to the CST parser, including a root flow collection.
                    if (! $flow
                        && ($indicator !== TokenType::DocumentStart || $next?->type !== TokenType::FlowCollection)
                        && str_contains($token->source, "\t")) {
                        $tab = $token;
                    }

                    $hasSpace = true;
                    break;
                case TokenType::Comment:
                    Input::validateCharacters($token->source, $token->offset, onError: $onError);

                    if (! $hasSpace) {
                        self::report($onError, 'MISSING_CHAR', 'Comments must be separated from other tokens by whitespace.', $token->offset, $end);
                    }

                    $text = substr($token->source, 1);
                    $text = $text === '' ? ' ' : $text;
                    $comment .= ($comment === '' ? '' : $commentSeparator) . $text;
                    $commentSeparator = '';
                    $atNewline = false;
                    break;
                case TokenType::Newline:
                    if ($atNewline) {
                        if ($comment !== '') {
                            $comment .= $token->source;
                        } elseif ($found === null || $indicator !== TokenType::SequenceItemIndicator) {
                            $spaceBefore = true;
                        }
                    } else {
                        $commentSeparator .= $token->source;
                    }

                    $atNewline = true;
                    $hasNewline = true;

                    if ($anchor !== null || $tag !== null) {
                        $newlineAfterProperty = $token;
                    }

                    $hasSpace = true;
                    break;
                case TokenType::Anchor:
                case TokenType::Tag:
                    if ($token->type === TokenType::Anchor) {
                        Input::validateCharacters($token->source, $token->offset, onError: $onError);

                        if ($anchor !== null) {
                            self::report($onError, 'MULTIPLE_ANCHORS', 'A node can have at most one anchor.', $token->offset, $end);
                        }

                        if (str_ends_with($token->source, ':')) {
                            self::report($onError, 'BAD_ALIAS', 'An anchor ending in : is ambiguous.', $end - 1, $end, Severity::Warning);
                        }

                        $anchor = $token;
                    } else {
                        if ($tag !== null) {
                            self::report($onError, 'MULTIPLE_TAGS', 'A node can have at most one tag.', $token->offset, $end);
                        }

                        $tag = $token;
                    }

                    $start ??= $token->offset;
                    $atNewline = false;
                    $hasSpace = false;
                    $requiresSpace = true;
                    break;
                case $indicator:
                    if ($anchor !== null || $tag !== null) {
                        self::report($onError, 'BAD_PROP_ORDER', 'Anchors and tags must follow the node indicator.', $token->offset, $end);
                    }

                    if ($found !== null) {
                        self::report($onError, 'UNEXPECTED_TOKEN', 'Unexpected repeated node indicator.', $token->offset, $end);
                    }

                    $found = $token;
                    $atNewline = $indicator === TokenType::SequenceItemIndicator || $indicator === TokenType::ExplicitKeyIndicator;
                    $hasSpace = false;
                    break;
                case TokenType::Comma:
                    if ($flow) {
                        if ($comma !== null) {
                            self::report($onError, 'UNEXPECTED_TOKEN', 'Unexpected repeated comma in flow collection.', $token->offset, $end);
                        }

                        $comma = $token;
                        $atNewline = false;
                        $hasSpace = false;
                        break;
                    }

                    // no break
                default:
                    self::report($onError, 'UNEXPECTED_TOKEN', "Unexpected {$token->type->value} token.", $token->offset, $end);
                    $atNewline = false;
                    $hasSpace = false;
            }
        }

        if ($requiresSpace && $next !== null
            && ! in_array($next->type, [TokenType::Space, TokenType::Newline, TokenType::Comma], true)
            && ! ($next instanceof FlowScalar && $next->type === TokenType::Scalar && $next->source === '')) {
            self::report($onError, 'MISSING_CHAR', 'Tags and anchors must be separated from the next token by whitespace.', $next->offset, $next->offset);
        }

        if ($tab !== null
            && (($atNewline && $tab->indent <= $parentIndent)
                || $next?->type === TokenType::BlockMap || $next?->type === TokenType::BlockSequence)) {
            self::report($onError, 'TAB_AS_INDENT', 'Tabs are not allowed as indentation.', $tab->offset, $tab->offset + strlen($tab->source));
        }

        return new self($start ?? $end, $end, $anchor, $tag, $found, $comma, $newlineAfterProperty, $spaceBefore, $hasNewline, $comment);
    }

    /**
     * Report a property diagnostic or throw when no handler is supplied.
     *
     * @param null|Closure(Diagnostic): void $onError
     */
    private static function report(?Closure $onError, string $code, string $message, int $start, int $end, Severity $severity = Severity::Error): void
    {
        $diagnostic = new Diagnostic($code, $message, [$start, $end], $severity);

        if ($onError === null) {
            throw new ParseException($diagnostic);
        }

        $onError($diagnostic);
    }
}
