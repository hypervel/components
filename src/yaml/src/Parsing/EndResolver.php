<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Closure;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;

use function strlen;
use function substr;

class EndResolver
{
    /**
     * Resolve comments and the source end following a node or document.
     *
     * @param list<SourceToken> $tokens
     * @param null|Closure(Diagnostic): void $onError
     * @return array{comment: string, offset: int}
     */
    public static function resolve(array $tokens, int $offset, bool $strict = true, ?Closure $onError = null): array
    {
        $comment = '';
        $separator = '';
        $hasSpace = false;

        foreach ($tokens as $token) {
            $diagnostic = null;

            switch ($token->type) {
                case TokenType::Space:
                    $hasSpace = true;
                    break;
                case TokenType::Comment:
                    Input::validateCharacters($token->source, $token->offset, onError: $onError);

                    if ($strict && ! $hasSpace) {
                        $diagnostic = new Diagnostic('MISSING_CHAR', 'Comments must be separated from other tokens by whitespace.', [$token->offset, $token->offset + strlen($token->source)]);
                    }

                    $text = substr($token->source, 1);
                    $comment .= ($comment === '' ? '' : $separator) . ($text === '' ? ' ' : $text);
                    $separator = '';
                    break;
                case TokenType::Newline:
                    if ($comment !== '') {
                        $separator .= $token->source;
                    }

                    $hasSpace = true;
                    break;
                default:
                    $diagnostic = new Diagnostic('UNEXPECTED_TOKEN', "Unexpected {$token->type->value} at node end.", [$token->offset, $token->offset + strlen($token->source)]);
            }

            if ($diagnostic !== null) {
                if ($onError === null) {
                    throw new ParseException($diagnostic);
                }

                $onError($diagnostic);
            }

            $offset += strlen($token->source);
        }

        return ['comment' => $comment, 'offset' => $offset];
    }
}
