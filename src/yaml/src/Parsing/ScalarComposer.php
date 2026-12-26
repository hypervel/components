<?php

declare(strict_types=1);

namespace Hypervel\Yaml\Parsing;

use Closure;
use Hypervel\Yaml\Cst\BlockScalar;
use Hypervel\Yaml\Cst\FlowScalar;
use Hypervel\Yaml\Cst\SourceToken;
use Hypervel\Yaml\Diagnostic;
use Hypervel\Yaml\Enums\Severity;
use Hypervel\Yaml\Enums\TokenType;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Nodes\Scalar as ScalarNode;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Schema\Tags\ScalarTag;
use Hypervel\Yaml\Schema\Tags\UnknownScalarTag;

use function sprintf;
use function strlen;

class ScalarComposer
{
    /**
     * Share document configuration across scalar composition without mutating tags.
     *
     * @param null|Closure(Diagnostic): void $onError
     */
    public function __construct(
        private readonly Schema $schema,
        private readonly Directives $directives,
        private readonly ParseOptions $options = new ParseOptions,
        private readonly ?Closure $onError = null,
    ) {
    }

    /**
     * Resolve scalar text, its effective tag and its original presentation.
     *
     * @return object{range: array{int, int, int}}&ScalarNode
     */
    public function compose(FlowScalar|BlockScalar $token, ?SourceToken $tag = null, bool $atKey = false, bool $atRoot = false): ScalarNode
    {
        $resolved = $token instanceof BlockScalar
            ? $token->resolve($this->options->strict, $atRoot, $this->onError)
            : $token->resolve($this->options->strict, $this->onError);
        $source = $resolved['value'];
        $tagName = $tag === null ? null : $this->directives->resolveTag(
            $tag->source,
            fn (string $message) => $this->report($tag, $message),
        );

        if ($atKey && $this->options->stringKeys) {
            $definition = $this->schema->string();
            $tagName = $tagName === null ? null : $definition->name();
            $value = $source;
        } else {
            $definition = match (true) {
                $tagName !== null => $this->explicitTag($source, $tagName, $tag),
                // @phpstan-ignore argument.type (only flow scalars have the plain scalar type)
                $token->type === TokenType::Scalar => $this->implicitTag($source, $token, $atKey),
                default => $this->schema->string(),
            };
            $owner = $tag ?? $token;
            $range = [$owner->offset, $owner instanceof SourceToken ? $owner->offset + strlen($owner->source) : $resolved['range'][1]];
            $context = new ParseContext($this->schema, $this->directives->version, $atKey, $range, $this->onError);
            $value = $definition->resolve($source, $context);

            if ($context->failed) {
                $definition = $this->schema->string();
                $value = $source;
            }
        }

        $node = ScalarNode::fromResolved($value, $definition, $this->schema, $source, $tagName);
        $node->range = $resolved['range'];
        $node->style = $resolved['style'];

        if ($resolved['comment'] !== '') {
            $node->comment = $resolved['comment'];
        }

        // @phpstan-ignore return.type (the range was assigned above)
        return $node;
    }

    /**
     * Select a scalar definition without losing unknown tags or invalid source text.
     */
    private function explicitTag(string $value, string $name, SourceToken $token): ScalarTag
    {
        if ($name === '!') {
            return $this->schema->string();
        }

        $definitions = $this->schema->definitions($name);
        $fallback = null;

        foreach ($definitions as $definition) {
            if (! $definition instanceof ScalarTag) {
                continue;
            }

            if ($definition->format() === null) {
                $fallback ??= $definition;
            }

            if (! $definition->isImplicit() || $definition->matches($value)) {
                return $definition;
            }
        }

        if ($fallback !== null) {
            return $fallback;
        }

        if ($definitions !== []) {
            $this->report($token, sprintf('Tag "%s" does not provide a scalar definition for this value.', $name));

            return $this->schema->string();
        }

        $this->report($token, sprintf('Unresolved YAML tag "%s".', $name), Severity::Warning);

        return new UnknownScalarTag($name);
    }

    /**
     * Infer plain scalar meaning and report differences from a compatibility schema.
     */
    private function implicitTag(string $value, FlowScalar $token, bool $atKey): ScalarTag
    {
        $definition = $this->schema->matchScalar($value, $atKey);

        if ($definition === null && $this->schema->strictScalars) {
            $this->report($token, 'The plain scalar does not match the YAML JSON schema.');
        }

        $definition ??= $this->schema->string();

        if ($this->schema->compatibility !== null) {
            $compatible = $this->schema->compatibility->matchScalar($value, $atKey) ?? $this->schema->compatibility->string();

            if ($definition->name() !== $compatible->name()) {
                $this->report($token, sprintf('This value resolves as "%s", but as "%s" in the compatibility schema.', $definition->name(), $compatible->name()), Severity::Warning);
            }
        }

        return $definition;
    }

    /**
     * Report a tag diagnostic at the owning source token.
     */
    private function report(SourceToken $token, string $message, Severity $severity = Severity::Error): void
    {
        $diagnostic = new Diagnostic('TAG_RESOLVE_FAILED', $message, [$token->offset, $token->offset + strlen($token->source)], $severity);

        if ($this->onError !== null) {
            ($this->onError)($diagnostic);
        } elseif ($severity === Severity::Error) {
            throw new ParseException($diagnostic);
        }
    }
}
