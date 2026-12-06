<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Support;

use Hypervel\Support\Str;
use InvalidArgumentException;
use Stringable;

use function array_unique;
use function array_values;
use function implode;
use function is_int;
use function is_string;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_replace_callback;
use function preg_split;
use function rawurlencode;
use function sprintf;
use function substr_count;

class UriTemplate implements Stringable
{
    private const int MAX_TEMPLATE_LENGTH = 1_000_000;

    private const int MAX_VARIABLE_LENGTH = 1_000_000;

    private const int MAX_TEMPLATE_EXPRESSIONS = 10_000;

    private const int MAX_REGEX_LENGTH = 1_000_000;

    private const string URI_TEMPLATE_PATTERN = '/^[a-zA-Z][a-zA-Z0-9+.-]*:\/\/.*{[^{}]+}.*/';

    /** @var list<string> */
    private array $variableNames;

    private ?string $compiledRegex = null;

    /**
     * Create a URI template.
     */
    public function __construct(private readonly string $template)
    {
        $this->validateLength($template, self::MAX_TEMPLATE_LENGTH, 'Template');

        if (! preg_match(self::URI_TEMPLATE_PATTERN, $template)) {
            throw new InvalidArgumentException('Invalid URI template: must be a valid URI template with at least one placeholder.');
        }

        $this->variableNames = $this->extractVariableNames($template);
    }

    /**
     * Match a URI and extract its template variables.
     *
     * @return null|array<string, string>
     */
    public function match(string $uri): ?array
    {
        $this->validateLength($uri, self::MAX_TEMPLATE_LENGTH, 'URI');

        $this->compiledRegex ??= $this->compileRegex();

        if (! preg_match($this->compiledRegex, $uri, $matches)) {
            return null;
        }

        $result = [];

        foreach ($this->variableNames as $i => $name) {
            $result[$name] = $matches[$i + 1] ?? '';
        }

        return $result;
    }

    /**
     * Expand the template with the given variables.
     *
     * @param array<string, mixed> $variables
     *
     * @throws InvalidArgumentException
     */
    public function expand(array $variables): string
    {
        return (string) preg_replace_callback('/\{(\w+)}/', function (array $matches) use ($variables): string {
            $value = $variables[$matches[1]] ?? null;

            if ((! is_string($value) && ! is_int($value)) || $value === '') {
                throw new InvalidArgumentException("Missing a value for the [{$matches[1]}] variable of URI template [{$this->template}].");
            }

            return rawurlencode((string) $value);
        }, $this->template);
    }

    /**
     * Get the distinct template variable names.
     *
     * @return list<string>
     */
    public function variableNames(): array
    {
        return array_values(array_unique($this->variableNames));
    }

    /**
     * Get the original template.
     */
    public function __toString(): string
    {
        return $this->template;
    }

    /**
     * Validate the length of a template component.
     */
    private function validateLength(string $str, int $max, string $context): void
    {
        throw_if(
            Str::length($str) > $max,
            InvalidArgumentException::class,
            sprintf('%s exceeds the maximum length of %d characters (received %d)', $context, $max, Str::length($str))
        );
    }

    /**
     * Extract the template variable names in occurrence order.
     *
     * @return list<string>
     */
    private function extractVariableNames(string $template): array
    {
        $expressionCount = 0;
        $names = [];

        $count = preg_match_all('/\{(\w+)}/', $template, $matches);

        // Each supported placeholder accounts for one opening and one closing brace.
        if ($count !== substr_count($template, '{') || $count !== substr_count($template, '}')) {
            throw new InvalidArgumentException("Invalid URI template [{$template}]: placeholders must be simple variable names such as {userId}.");
        }

        foreach ($matches[1] as $name) {
            ++$expressionCount;

            throw_if(
                $expressionCount > self::MAX_TEMPLATE_EXPRESSIONS,
                InvalidArgumentException::class,
                sprintf('Template contains too many expressions (max %d)', self::MAX_TEMPLATE_EXPRESSIONS)
            );

            $this->validateLength($name, self::MAX_VARIABLE_LENGTH, 'Variable name');
            $names[] = $name;
        }

        return $names;
    }

    /**
     * Compile the template to a matching expression.
     */
    private function compileRegex(): string
    {
        $regexParts = [];
        $captures = [];
        $captureIndex = 0;

        $segments = preg_split('/(\{\w+})/', $this->template, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        throw_unless(
            $segments,
            InvalidArgumentException::class,
            'Failed to compile URI template regex: preg_split error'
        );

        foreach ($segments as $segment) {
            $isVariable = preg_match('/^\{(\w+)}$/', $segment, $matches);

            throw_if(
                $isVariable === false,
                InvalidArgumentException::class,
                'Failed to validate template segment: preg_match error'
            );

            if ($isVariable !== 1) {
                $regexParts[] = preg_quote($segment, '#');
                continue;
            }

            ++$captureIndex;
            $name = $matches[1];

            // Enforce repeated values during matching while keeping every occurrence's capture position.
            $regexParts[] = isset($captures[$name]) ? '(\g{' . $captures[$name] . '})' : '([^/]+)';
            $captures[$name] ??= $captureIndex;
        }

        $pattern = '#^' . implode('', $regexParts) . '$#';

        $this->validateLength($pattern, self::MAX_REGEX_LENGTH, 'Generated regex pattern');

        return $pattern;
    }
}
