<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Closure;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Parsing\BlockScalarResolver;

class BlockScalar extends Token
{
    public string $source = '';

    /**
     * Create a block scalar with its header and source properties.
     *
     * @param list<Token> $properties
     */
    public function __construct(int $offset, public int $indent, public array $properties = [])
    {
        parent::__construct(TokenType::BlockScalar, $offset);
    }

    /**
     * Resolve the scalar's text and presentation without applying a schema.
     *
     * @param null|Closure(Diagnostic): void $onError
     * @return array{value: string, style: ?ScalarStyle, comment: string, range: array{int, int, int}}
     */
    public function resolve(bool $strict = true, bool $atRoot = false, ?Closure $onError = null): array
    {
        return BlockScalarResolver::resolve($this, $strict, $atRoot, $onError);
    }

    /**
     * Reconstruct the scalar header and content.
     */
    public function toSource(): string
    {
        $source = '';

        foreach ($this->properties as $token) {
            $source .= $token->toSource();
        }

        return $source . $this->source;
    }
}
