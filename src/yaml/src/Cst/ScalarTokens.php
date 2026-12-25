<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Serialization\StringifyContext;
use InvalidArgumentException;

use function array_filter;
use function array_key_last;
use function array_slice;
use function array_values;
use function str_repeat;
use function str_starts_with;
use function strpos;
use function substr;

class ScalarTokens
{
    /**
     * Create scalar syntax with explicit body and parent indentation.
     *
     * Plain text is not checked against a resolution schema. Select a quoted
     * style when a numeric or boolean spelling must remain a string.
     *
     * @param null|list<SourceToken> $end trailing trivia, or block-header trivia
     */
    public static function create(
        string $value,
        int $indent = 2,
        int $parentIndent = 0,
        ScalarStyle $style = ScalarStyle::Plain,
        int $offset = -1,
        ?array $end = null,
        bool $implicitKey = false,
        bool $inFlow = false,
    ): FlowScalar|BlockScalar {
        if ($parentIndent < 0 || $indent <= $parentIndent) {
            throw new InvalidArgumentException('The scalar body indentation must exceed its nonnegative parent indentation.');
        }

        $context = new StringifyContext(Schema::failsafe(), new DumpOptions(lineWidth: 0));
        $context->indent = str_repeat(' ', $indent);
        $context->blockIndentStep = $indent - $parentIndent;
        $context->implicitKey = $implicitKey;
        $context->inFlow = $inFlow;
        $source = $context->string($value, $style);
        $block = $source[0] === '|' || $source[0] === '>';
        $trivia = [];

        foreach ($end ?? [new SourceToken(TokenType::Newline, -1, $parentIndent, "\n")] as $token) {
            if ($token->type === TokenType::Space || $token->type === TokenType::Comment || $token->type === TokenType::Newline) {
                $trivia[] = clone $token;

                if ($block && $token->type === TokenType::Newline) {
                    break;
                }
            }
        }

        if ($block) {
            $headerEnd = strpos($source, "\n");
            // @phpstan-ignore argument.type (a block scalar's source has a header line)
            $header = new SourceToken(TokenType::BlockScalarHeader, $offset, $parentIndent, substr($source, 0, $headerEnd));

            if ($trivia === [] || $trivia[array_key_last($trivia)]->type !== TokenType::Newline) {
                $trivia[] = new SourceToken(TokenType::Newline, -1, $parentIndent, "\n");
            }

            $token = new BlockScalar($offset, $parentIndent, [$header, ...$trivia]);
            $token->source = substr($source, $headerEnd + 1) . "\n";

            return $token;
        }

        $type = match ($source[0]) {
            '"' => TokenType::DoubleQuotedScalar,
            "'" => TokenType::SingleQuotedScalar,
            default => TokenType::Scalar,
        };
        $token = new FlowScalar($type, $offset, $parentIndent, $source);
        $token->end = $trivia;

        return $token;
    }

    /**
     * Return replacement scalar syntax without changing the original token or trivia.
     *
     * Indentation describes the new placement, not the old token's kind. Retained
     * offsets describe the original source; reparse output for new positions.
     */
    public static function replace(
        Token $token,
        string $value,
        int $indent = 2,
        int $parentIndent = 0,
        ?ScalarStyle $style = null,
        bool $implicitKey = false,
        bool $inFlow = false,
    ): FlowScalar|BlockScalar {
        if ($token instanceof BlockScalar) {
            $header = $token->properties[0] ?? null;

            if (! $header instanceof SourceToken || $header->type !== TokenType::BlockScalarHeader) {
                throw new InvalidArgumentException('The block scalar must have a header token.');
            }

            $style ??= str_starts_with($header->source, '>') ? ScalarStyle::Folded : ScalarStyle::Literal;
            $end = array_values(array_filter(array_slice($token->properties, 1), fn ($part) => $part instanceof SourceToken));
        } else {
            $style ??= match ($token->type) {
                TokenType::SingleQuotedScalar => ScalarStyle::SingleQuoted,
                TokenType::DoubleQuotedScalar => ScalarStyle::DoubleQuoted,
                default => ScalarStyle::Plain,
            };
            $end = match (true) {
                $token instanceof FlowScalar, $token instanceof FlowCollection,
                $token instanceof Document, $token instanceof DocumentEnd => $token->end,
                $token instanceof BlockCollection => null,
                default => [],
            };
        }

        $replacement = self::create($value, $indent, $parentIndent, $style, $token->offset, $end, $implicitKey, $inFlow);

        if ($replacement instanceof FlowScalar && ($token instanceof SourceToken || $token instanceof Collection || $token instanceof BlockScalar)) {
            $replacement->indent = $token->indent;
        }

        return $replacement;
    }
}
