<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Hypervel\Data\Optional;
use Hypervel\Saloon\Http\UrlResolver;
use Hypervel\SdkGenerator\Definition\NameKind;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\GenerationContext;
use Hypervel\SdkGenerator\Generation\PhpType;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledOperation;
use Hypervel\SdkGenerator\OpenApi\Model\CompiledParameter;
use Hypervel\SdkGenerator\OpenApi\Model\Schema;
use Hypervel\SdkGenerator\OpenApi\Model\ValueCodec;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\Support\Json;
use Nette\PhpGenerator\Literal;
use Nette\PhpGenerator\Method;
use Nette\PhpGenerator\PhpNamespace;
use SensitiveParameter;

use function array_any;
use function array_filter;
use function array_keys;
use function array_unique;
use function implode;
use function rawurlencode;
use function str_replace;
use function str_starts_with;
use function strpos;
use function uksort;

class ParameterRenderer
{
    /** @var array<int, string> */
    private array $properties = [];

    /** @var array<int, SourceNode> */
    private array $fixed = [];

    /** @var array<string, true> */
    private array $helpers = [];

    /**
     * Resolve constructor bindings once for one request and its wire methods.
     */
    public function __construct(
        private readonly GenerationContext $context,
        private readonly PhpNamespace $namespace,
        private readonly ValueRenderer $values,
        private readonly CompiledOperation $operation,
    ) {
        $names = [];

        foreach ($operation->parameters as $index => $parameter) {
            foreach ($operation->fixedParameters as $binding) {
                if ($binding['parameter'] === $parameter) {
                    $this->fixed[$index] = $binding['value'];
                    continue 2;
                }
            }

            $source = $parameter->source;
            $name = $context->names->resolve($source->name, NameKind::Parameter, $source->rawSource->node);

            if (isset($names[$name])) {
                throw new GenerationException("Request parameters collide as [{$name}] at [{$names[$name]}] and [{$source->rawSource->node->location}]. Configure a naming callback for these parameters.");
            }

            $names[$name] = $source->rawSource->node->location;
            $this->properties[$index] = $name;
        }
    }

    /**
     * Return shared encoding helpers referenced by the rendered request.
     *
     * @return list<string>
     */
    public function helpers(): array
    {
        return array_keys($this->helpers);
    }

    /**
     * Add inputs while retaining schema absence, metadata and credential sensitivity.
     */
    public function addParameters(Method $constructor, bool $promoted = true): void
    {
        $properties = $this->properties;
        $positions = [];

        foreach ($properties as $index => $name) {
            $source = $this->operation->parameters[$index]->source;
            $positions[$index] = $source->location === 'path'
                ? strpos($this->operation->source->path, '{' . $source->name . '}')
                : PHP_INT_MAX;
        }

        uksort($properties, static fn (int $left, int $right): int => $positions[$left] <=> $positions[$right]);

        foreach ($properties as $index => $name) {
            $parameter = $this->operation->parameters[$index];
            $source = $parameter->source;
            $type = $parameter->codec === ValueCodec::Raw ? new PhpType('string') : $this->context->types->resolve($parameter->schema);

            if (! $source->required) {
                $type = PhpType::union($type, new PhpType(Optional::class));
            }

            $member = $promoted ? $constructor->addPromotedParameter($name)->setProtected() : $constructor->addParameter($name);
            $member->setType($type->signature($this->namespace));

            if (! $source->required) {
                $optional = Imports::add($this->namespace, Optional::class);
                $member->setDefaultValue(new Literal('new ' . $optional));
            }

            $description = Description::normalize($source->description);
            $deprecated = $source->deprecated;
            $node = $parameter->schema === null ? null : $this->context->schema($parameter->schema);

            if ($node !== null) {
                $declaration = $this->context->classes->get($parameter->schema);
                $metadata = SchemaDocumentation::occurrence($node, $declaration->primary ?? $parameter->schema->source, $declaration !== null);
                $description = Description::normalize(implode("\n\n", array_unique(array_filter(
                    [$description, $metadata->description],
                    static fn (?string $value): bool => $value !== null,
                ))));
                $deprecated = $deprecated || $metadata->deprecated;
            }

            $comment = $type->document($this->namespace) . ' $' . $name;

            if ($description !== null || $deprecated || $type->doc !== (new PhpType($type->native))->doc) {
                $constructor->addComment('@param ' . $comment . ($deprecated ? ' Deprecated.' : '') . ($description === null ? '' : ' ' . $description));
            }

            if ($node !== null && array_any(
                $node->composition->branches,
                static fn (Schema $schema): bool => $schema->format === 'password',
            )) {
                Imports::add($this->namespace, SensitiveParameter::class);
                $member->addAttribute(SensitiveParameter::class);
            }
        }
    }

    /**
     * Render exact path and query values, with optional already-wire pagination replacements.
     *
     * @param array<string, array{condition: string, value: string}> $queryOverrides
     */
    public function endpoint(array $queryOverrides = []): string
    {
        $path = [];
        $query = [];
        $filterEmpty = false;
        $requiredQuery = false;

        foreach ($this->operation->parameters as $index => $parameter) {
            if ($parameter->source->location === 'path') {
                $path[] = ValueRenderer::literal('{' . $parameter->source->name . '}') . ' => ' . $this->encoded($parameter, $this->value($index), $this->pointer($parameter));
            } elseif ($parameter->source->location === 'query') {
                $filterEmpty = $filterEmpty || $parameter->codec === ValueCodec::Style;
                $requiredQuery = $requiredQuery || ($parameter->codec !== ValueCodec::Style
                    && ($parameter->source->required || isset($this->fixed[$index])));
                $statement = '$query[] = ' . $this->encoded($parameter, $this->value($index), $this->pointer($parameter)) . ';';
                $statement = $this->whenPresent($index, $statement);
                $override = $queryOverrides[$parameter->source->name] ?? null;

                if ($override !== null) {
                    $replacement = '$query[] = ' . $this->encoded($parameter, $override['value'], $this->pointer($parameter)) . ';';
                    $statement = 'if (' . $override['condition'] . ") {\n    {$replacement}\n} "
                        . (str_starts_with($statement, 'if (') ? 'else' . $statement : "else {\n" . $this->indent($statement) . "\n}");
                }

                $query[] = $statement;
            }
        }

        $template = ValueRenderer::literal($this->operation->source->path);
        $endpoint = $path === [] ? $template : 'strtr(' . $template . ", [\n    " . implode(",\n    ", $path) . ",\n])";

        if ($query === [] && $this->operation->server === null) {
            return 'return ' . $endpoint . ';';
        }

        $body = '$endpoint = ' . $endpoint . ';';

        if ($query !== []) {
            $parts = $filterEmpty ? "array_filter(\$query, static fn (string \$part): bool => \$part !== '')" : '$query';
            $body .= "\n\n\$query = [];\n\n" . implode("\n\n", $query) . "\n\n\$query = implode('&', {$parts});\n\n";
            $body .= $requiredQuery ? "\$endpoint .= '?' . \$query;"
                : "if (\$query !== '') {\n    \$endpoint .= '?' . \$query;\n}";
        }

        if ($this->operation->server !== null) {
            $resolver = Imports::add($this->namespace, UrlResolver::class);
            $base = ValueRenderer::literal((string) $this->operation->server->uri);

            return $body . "\n\nreturn (string) {$resolver}::resolve({$base}, \$endpoint, false);";
        }

        return $body . "\n\nreturn \$endpoint;";
    }

    /**
     * Add parameter headers to the request's shared default-header map.
     */
    public function headers(): string
    {
        $statements = [];

        foreach ($this->operation->parameters as $index => $parameter) {
            if ($parameter->source->location !== 'header') {
                continue;
            }

            $name = ValueRenderer::literal($parameter->source->name);
            $value = $this->encoded($parameter, $this->value($index), $this->pointer($parameter));
            $statement = $parameter->codec === ValueCodec::Style
                ? "\$header = {$value};\n\nif (\$header !== null) {\n    \$headers[{$name}] = \$header;\n}"
                : "\$headers[{$name}] = {$value};";
            $statements[] = $this->whenPresent($index, $statement);
        }

        return implode("\n\n", $statements);
    }

    /**
     * Apply cookie values to the per-attempt pending request rather than request repositories.
     */
    public function cookies(): string
    {
        $statements = [];

        foreach ($this->operation->parameters as $index => $parameter) {
            if ($parameter->source->location !== 'cookie') {
                continue;
            }

            $name = ValueRenderer::literal($parameter->source->name);
            $value = $this->encoded($parameter, $this->value($index), $this->pointer($parameter));
            $helper = $this->helper('applyCookie');
            $statement = $parameter->codec === ValueCodec::Style
                ? "\$cookie = {$value};\n\nif (\$cookie !== null) {\n    {$helper}(\$pendingRequest, {$name}, \$cookie);\n}"
                : "{$helper}(\$pendingRequest, {$name}, {$value});";
            $statements[] = $this->whenPresent($index, $statement);
        }

        return implode("\n\n", $statements);
    }

    /**
     * Convert caller inputs once, leaving fixed variant literals under encoder ownership.
     */
    private function value(int $index): string
    {
        if (isset($this->fixed[$index])) {
            return ValueRenderer::literal($this->fixed[$index]->toNative());
        }

        $parameter = $this->operation->parameters[$index];
        $value = '$this->' . $this->properties[$index];

        if ($parameter->codec === ValueCodec::Raw) {
            return $value;
        }

        return $parameter->schema === null
            ? $this->values->serialize(null, $value, $this->pointer($parameter))
            : $this->values->serializeProperty($parameter->schema, $value, $this->pointer($parameter));
    }

    /**
     * Encode already-converted values using their location and declared style or content.
     */
    private function encoded(CompiledParameter $parameter, string $value, string $pointer): string
    {
        $source = $parameter->source;
        $name = ValueRenderer::literal($source->name);

        if ($parameter->codec !== ValueCodec::Style) {
            $value = match ($parameter->codec) {
                ValueCodec::Json => Imports::add($this->namespace, Json::class) . "::encode({$value})",
                ValueCodec::Text => $this->helper('scalar') . "({$value}, {$pointer})",
                default => $value,
            };

            return match ($source->location) {
                'path' => "rawurlencode({$value})",
                'query' => ValueRenderer::literal(rawurlencode($source->name) . '=') . " . rawurlencode({$value})",
                default => $value,
            };
        }

        $explode = ValueRenderer::literal($source->collectionFormat === 'multi' || $source->explode);
        $separator = ValueRenderer::literal(match ($source->collectionFormat ?? $source->style) {
            'ssv', 'spaceDelimited' => ' ',
            'tsv' => "\t",
            'pipes', 'pipeDelimited' => '|',
            default => ',',
        });
        /** @var 'cookie'|'header'|'path'|'query' $location */
        $location = $source->location;
        $helper = $this->helper($location);
        $queryOptions = ($separator === "','" ? '' : ', separator: ' . $separator)
            . ($source->style === 'deepObject' ? ', deep: true' : '')
            . ($source->allowReserved ? ', allowReserved: true' : '');

        return match ($location) {
            'path' => $helper . '(' . $name . ', ' . $value . ', ' . ValueRenderer::literal($source->style ?? 'simple') . ", {$explode}, {$pointer}, {$separator})",
            'query' => $helper . "({$name}, {$value}, {$explode}, {$pointer}{$queryOptions})",
            'header' => $helper . "({$value}, {$explode}, {$pointer}, {$separator})",
            'cookie' => $helper . "({$value}, {$explode}, {$pointer})",
        };
    }

    /**
     * Keep Optional checks outside value conversion without filtering falsy values.
     */
    private function whenPresent(int $index, string $statement): string
    {
        if (isset($this->fixed[$index]) || $this->operation->parameters[$index]->source->required) {
            return $statement;
        }

        $optional = Imports::add($this->namespace, Optional::class);

        return 'if (! $this->' . $this->properties[$index] . ' instanceof ' . $optional . ") {\n" . $this->indent($statement) . "\n}";
    }

    /**
     * Identify the input by wire location and literal parameter name.
     */
    private function pointer(CompiledParameter $parameter): string
    {
        return ValueRenderer::literal('/' . $parameter->source->location . '/' . str_replace(['~', '/'], ['~0', '~1'], $parameter->source->name));
    }

    /**
     * Register an encoding helper while resolving its artifact import.
     */
    private function helper(string $method): string
    {
        $this->helpers[$method] = true;

        return Imports::add($this->namespace, $this->context->model->definition->package->namespace . '\Support\Parameters') . '::' . $method;
    }

    /**
     * Indent a generated statement inside a conditional block.
     */
    private function indent(string $statement): string
    {
        return '    ' . str_replace("\n", "\n    ", $statement);
    }
}
