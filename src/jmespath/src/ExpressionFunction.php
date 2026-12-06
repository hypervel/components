<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use Closure;
use InvalidArgumentException;

use function array_map;
use function array_values;
use function count;
use function explode;
use function in_array;
use function preg_match;
use function str_ends_with;
use function substr;

/**
 * A JMESPath function's name and signature, with the callback that implements an extension.
 *
 * Signatures use the specification's types: any, null, boolean, number, string, array,
 * object and expression, plus array[T] and expression->T, alternatives joined by "|",
 * and "..." after the last argument when it may repeat (at least once).
 */
final readonly class ExpressionFunction
{
    /**
     * The types an argument may have.
     */
    private const array TYPES = ['any', 'null', 'boolean', 'number', 'string', 'array', 'object', 'expression'];

    /**
     * The alternatives each argument accepts: a type, and the type its elements hold or its expression returns.
     *
     * @var list<list<array{type: string, of: ?string}>>
     */
    public array $parameters;

    /**
     * Whether the last argument may repeat.
     */
    public bool $variadic;

    /**
     * Create a function definition.
     *
     * @param list<string> $arguments The type of each argument, such as "string", "array[number]" or "object..."
     * @param null|Closure $callback The extension's implementation; the standard functions have none
     */
    public function __construct(
        public string $name,
        public array $arguments,
        public ?Closure $callback = null,
    ) {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1) {
            throw new InvalidArgumentException("The JMESPath function name [{$name}] must be an identifier.");
        }

        $parameters = [];
        $variadic = false;
        $last = count($arguments) - 1;

        foreach (array_values($arguments) as $index => $type) {
            if (str_ends_with($type, '...')) {
                if ($index !== $last) {
                    throw new InvalidArgumentException("Only the last argument of the JMESPath function [{$name}] may repeat.");
                }

                $variadic = true;
                $type = substr($type, 0, -3);
            }

            $parameters[] = array_map(
                fn (string $alternative): array => $this->parseType($alternative),
                explode('|', $type),
            );
        }

        $this->parameters = $parameters;
        $this->variadic = $variadic;
    }

    /**
     * Return the fewest arguments the function accepts.
     */
    public function minimumArguments(): int
    {
        return count($this->parameters);
    }

    /**
     * Return the most arguments the function accepts, or null when the last one repeats.
     */
    public function maximumArguments(): ?int
    {
        return $this->variadic ? null : count($this->parameters);
    }

    /**
     * Parse one alternative of an argument's type.
     *
     * @return array{type: string, of: ?string}
     */
    private function parseType(string $alternative): array
    {
        if (preg_match('/^array\[(\w+)\]$/D', $alternative, $matches) === 1) {
            [$type, $of] = ['array', $matches[1]];
        } elseif (preg_match('/^expression->(\w+)$/D', $alternative, $matches) === 1) {
            [$type, $of] = ['expression', $matches[1]];
        } else {
            [$type, $of] = [$alternative, null];
        }

        if (! in_array($type, self::TYPES, true) || ($of !== null && ($of === 'expression' || ! in_array($of, self::TYPES, true)))) {
            throw new InvalidArgumentException("The JMESPath function [{$this->name}] has an unknown argument type [{$alternative}].");
        }

        return ['type' => $type, 'of' => $of];
    }
}
