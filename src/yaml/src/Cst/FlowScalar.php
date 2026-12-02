<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Cst;

use Closure;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Parsing\FlowScalarResolver;

class FlowScalar extends SourceToken
{
    /** @var list<SourceToken> */
    public array $end = [];

    /**
     * Resolve the scalar's text and presentation without applying a schema.
     *
     * @param null|Closure(Diagnostic): void $onError
     * @return array{value: string, style: ?ScalarStyle, comment: string, range: array{int, int, int}}
     */
    public function resolve(bool $strict = true, ?Closure $onError = null): array
    {
        return FlowScalarResolver::resolve($this, $strict, $onError);
    }

    /**
     * Reconstruct the scalar and its trailing source tokens.
     */
    public function toSource(): string
    {
        $source = $this->source;

        foreach ($this->end as $token) {
            $source .= $token->source;
        }

        return $source;
    }
}
