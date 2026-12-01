<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Enums;

use Hypervel\Yaml\Parsing\Lexer;

enum TokenType: string
{
    case ByteOrderMark = 'byte-order-mark';
    case DocumentMode = 'doc-mode';
    case DocumentStart = 'doc-start';
    case DocumentEnd = 'doc-end';
    case Space = 'space';
    case Comment = 'comment';
    case Newline = 'newline';
    case DirectiveLine = 'directive-line';
    case Anchor = 'anchor';
    case Tag = 'tag';
    case SequenceItemIndicator = 'seq-item-ind';
    case ExplicitKeyIndicator = 'explicit-key-ind';
    case MapValueIndicator = 'map-value-ind';
    case FlowMapStart = 'flow-map-start';
    case FlowMapEnd = 'flow-map-end';
    case FlowSequenceStart = 'flow-seq-start';
    case FlowSequenceEnd = 'flow-seq-end';
    case FlowErrorEnd = 'flow-error-end';
    case Comma = 'comma';
    case BlockScalarHeader = 'block-scalar-header';
    case Alias = 'alias';
    case Scalar = 'scalar';
    case SingleQuotedScalar = 'single-quoted-scalar';
    case DoubleQuotedScalar = 'double-quoted-scalar';
    case Error = 'error';
    case Directive = 'directive';
    case Document = 'document';
    case BlockScalar = 'block-scalar';
    case BlockMap = 'block-map';
    case BlockSequence = 'block-seq';
    case FlowCollection = 'flow-collection';

    /**
     * Identify a lexeme without interpreting scalar content.
     */
    public static function fromLexeme(string $source): ?self
    {
        return match ($source) {
            Lexer::BOM => self::ByteOrderMark,
            Lexer::DOCUMENT => self::DocumentMode,
            Lexer::FLOW_END => self::FlowErrorEnd,
            Lexer::SCALAR => self::Scalar,
            '---' => self::DocumentStart,
            '...' => self::DocumentEnd,
            '', "\n", "\r\n", "\r" => self::Newline,
            '-' => self::SequenceItemIndicator,
            '?' => self::ExplicitKeyIndicator,
            ':' => self::MapValueIndicator,
            '{' => self::FlowMapStart,
            '}' => self::FlowMapEnd,
            '[' => self::FlowSequenceStart,
            ']' => self::FlowSequenceEnd,
            ',' => self::Comma,
            default => match ($source[0]) {
                ' ', "\t" => self::Space,
                '#' => self::Comment,
                '%' => self::DirectiveLine,
                '*' => self::Alias,
                '&' => self::Anchor,
                '!' => self::Tag,
                "'" => self::SingleQuotedScalar,
                '"' => self::DoubleQuotedScalar,
                '|', '>' => self::BlockScalarHeader,
                default => null,
            },
        };
    }
}
