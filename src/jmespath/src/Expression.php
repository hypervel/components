<?php

declare(strict_types=1);

namespace Hypervel\JmesPath;

use Closure;
use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\Exceptions\InvalidExpressionException;
use Hypervel\JmesPath\Exceptions\SyntaxErrorException;
use JsonException;
use stdClass;

use function array_is_list;
use function array_key_first;
use function array_keys;
use function count;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_encode;
use function max;
use function mb_check_encoding;
use function sprintf;
use function str_starts_with;
use function strlen;

final class Expression
{
    public const int DEFAULT_WORK_UNITS = 250_000;

    /**
     * Measure literals as compact JSON, so non-ASCII text counts its UTF-8 bytes.
     */
    private const int LITERAL_ENCODING_FLAGS = JSON_PRESERVE_ZERO_FRACTION
        | JSON_THROW_ON_ERROR
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE;

    /**
     * The estimated bytes retained by each AST node and the closure built from it.
     */
    private const int NODE_WEIGHT = 1_024;

    /**
     * The estimated bytes retained by each decoded literal value, before its text.
     */
    private const int LITERAL_VALUE_WEIGHT = 128;

    /**
     * The program compiled from the AST, built on the first search.
     *
     * @var null|Closure(mixed, Evaluation): mixed
     */
    private ?Closure $program = null;

    /**
     * The estimated bytes the expression retains, computed when first asked.
     */
    private ?int $weight = null;

    /** @var array<string, mixed> A detached tree suitable for storage. */
    public array $ast {
        get => $this->associative ? $this->tree : self::detachObjects($this->tree);
    }

    /**
     * Create an expression.
     *
     * @param array<string, mixed> $tree
     * @param bool $associative Whether JSON objects are PHP arrays rather than stdClass objects
     * @param int $workUnits The budget a search spends when it is given none
     */
    private function __construct(
        public readonly string $source,
        private readonly array $tree,
        public readonly bool $associative,
        public readonly ExpressionFunctions $functions,
        private readonly int $workUnits,
    ) {
    }

    /**
     * Compile a JMESPath expression within the given limits.
     *
     * @param bool $associative Whether JSON objects are PHP arrays rather than stdClass objects
     * @param int $workUnits The budget a search spends when it is given none
     *
     * @throws InvalidExpressionException
     */
    public static function compile(
        string $source,
        ExpressionLimits $limits = new ExpressionLimits,
        bool $associative = false,
        ExpressionFunctions $functions = new ExpressionFunctions,
        int $workUnits = self::DEFAULT_WORK_UNITS,
    ): self {
        if (strlen($source) > $limits->bytes) {
            throw new InvalidExpressionException([sprintf(
                'The :attribute expression may not be greater than [%d] bytes.',
                $limits->bytes,
            )]);
        }

        if ($source === '' || ! mb_check_encoding($source, 'UTF-8')) {
            throw new InvalidExpressionException([
                'The :attribute field must contain a valid UTF-8 JMESPath expression.',
            ]);
        }

        try {
            $ast = (new Parser(new Lexer($associative), $limits))->parse($source);
        } catch (SyntaxErrorException $exception) {
            throw new InvalidExpressionException([
                'The :attribute field must contain valid JMESPath syntax.',
            ], $exception);
        }

        $messages = [];
        $depth = 0;
        self::inspect($ast, 1, $depth, $limits, $associative, $functions, $messages);

        if ($depth > $limits->depth) {
            $messages[] = sprintf(
                'The :attribute expression may not nest more than [%d] levels.',
                $limits->depth,
            );
        }

        if ($messages !== []) {
            throw new InvalidExpressionException($messages);
        }

        return new self($source, $ast, $associative, $functions, $workUnits);
    }

    /**
     * Restore an expression from an AST that compile() produced with the same mode and functions.
     *
     * The AST is trusted and not checked again; untrusted expressions go through compile().
     *
     * @param array<string, mixed> $ast
     * @param bool $associative Whether JSON objects are PHP arrays rather than stdClass objects
     * @param int $workUnits The budget a search spends when it is given none
     */
    public static function fromAst(
        string $source,
        array $ast,
        bool $associative = false,
        ExpressionFunctions $functions = new ExpressionFunctions,
        int $workUnits = self::DEFAULT_WORK_UNITS,
    ): self {
        return new self($source, $associative ? $ast : self::detachObjects($ast), $associative, $functions, $workUnits);
    }

    /**
     * Compare a stored tree with this expression without exporting its literals.
     *
     * @param array<string, mixed> $ast
     */
    public function hasAst(array $ast): bool
    {
        return $this->associative ? $this->tree === $ast : self::sameValue($this->tree, $ast);
    }

    /**
     * Copy object literals while leaving scalar arrays to PHP's copy-on-write.
     */
    private static function detachObjects(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return (object) self::detachObjects(get_object_vars($value));
        }

        if (is_array($value)) {
            foreach ($value as $key => $element) {
                if (is_array($element) || $element instanceof stdClass) {
                    $copy = self::detachObjects($element);
                    if ($copy !== $element) {
                        $value[$key] = $copy;
                    }
                }
            }
        }

        return $value;
    }

    private static function sameValue(mixed $left, mixed $right): bool
    {
        if ($left === $right) {
            return true;
        }

        if ($left instanceof stdClass && $right instanceof stdClass) {
            return self::sameValue(get_object_vars($left), get_object_vars($right));
        }

        if (! is_array($left) || ! is_array($right) || array_keys($left) !== array_keys($right)) {
            return false;
        }

        foreach ($left as $key => $element) {
            if (! self::sameValue($element, $right[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluate the expression against JSON data within a budget of work units.
     *
     * @param null|int $workUnits The budget for this search, or null for the expression's own budget
     *
     * @throws EvaluationException
     */
    public function search(mixed $data, ?int $workUnits = null): mixed
    {
        // Building never yields, so coroutines sharing this expression cannot
        // see a partly built program.
        $this->program ??= (new Compiler($this->associative, $this->functions))->compile($this->tree);
        $evaluation = new Evaluation($workUnits ?? $this->workUnits, $this->associative);

        return $evaluation->result(($this->program)($data, $evaluation));
    }

    /**
     * Return the estimated bytes the expression retains, including its program once built.
     */
    public function weight(): int
    {
        return $this->weight ??= strlen($this->source) + self::weighNode($this->tree);
    }

    /**
     * Inspect AST depth, functions, literals, and multi-select keys.
     *
     * The parser has already bounded nesting and node count; left-associated
     * chains (`a.b.c`) add AST depth without nesting, so depth is measured here.
     *
     * @param array<string, mixed> $node
     * @param list<string> $messages
     */
    private static function inspect(
        array $node,
        int $currentDepth,
        int &$depth,
        ExpressionLimits $limits,
        bool $associative,
        ExpressionFunctions $functions,
        array &$messages,
    ): void {
        $depth = max($depth, $currentDepth);

        if ($currentDepth > $limits->depth) {
            return;
        }

        $type = $node['type'];

        if ($type === 'function') {
            $name = $node['value'];
            $function = $functions->find($name);
            $given = count($node['children']);

            if ($function === null) {
                $messages[] = "The :attribute expression function [{$name}] is not supported.";
            } elseif ($given < $function->minimumArguments() || $given > ($function->maximumArguments() ?? $given)) {
                $required = $function->minimumArguments();
                $messages[] = sprintf(
                    'The :attribute expression function [%s] requires %s [%d] %s; [%d] given.',
                    $name,
                    $function->variadic ? 'at least' : 'exactly',
                    $required,
                    $required === 1 ? 'argument' : 'arguments',
                    $given,
                );
            }
        }

        if ($type === 'slice' && $node['value'][2] === 0) {
            $messages[] = 'The :attribute expression slice step may not be zero.';
        }

        if ($type === 'literal') {
            try {
                $literalBytes = strlen(json_encode($node['value'], self::LITERAL_ENCODING_FLAGS));
                $representable = ! $associative || ! self::hasIntegerKeyedMap($node['value']);
            } catch (JsonException) {
                $literalBytes = 0;
                $representable = false;
            }

            if (! $representable) {
                $messages[] = 'The :attribute expression contains an invalid literal value.';
            }

            if ($literalBytes > $limits->bytes) {
                $messages[] = sprintf(
                    'The :attribute expression contains a literal greater than [%d] bytes.',
                    $limits->bytes,
                );
            }
        }

        if ($type === 'key_val_pair') {
            $key = $node['value'];

            // Associative maps cannot hold a name that PHP turns into an integer
            // key, and objects cannot hold a property name starting with a null byte.
            if ($associative && is_int(array_key_first([$key => true]))) {
                $messages[] = "The :attribute expression multi-select key [{$key}] cannot be used in associative mode.";
            } elseif (! $associative && str_starts_with($key, "\0")) {
                $messages[] = 'The :attribute expression multi-select key may not start with a null byte.';
            }
        }

        foreach ($node['children'] ?? [] as $child) {
            self::inspect($child, $currentDepth + 1, $depth, $limits, $associative, $functions, $messages);

            if ($depth > $limits->depth) {
                return;
            }
        }
    }

    /**
     * Return the estimated bytes an AST node, its descendants and their closures retain.
     *
     * @param array<string, mixed> $node
     */
    private static function weighNode(array $node): int
    {
        $weight = self::NODE_WEIGHT;
        $type = $node['type'];

        if (in_array($type, ['field', 'key_val_pair', 'variable', 'variable_binding'], true)) {
            $weight += strlen($node['value']);
        } elseif ($type === 'literal') {
            $weight += self::weighLiteral($node['value']);
        }

        foreach ($node['children'] ?? [] as $child) {
            $weight += self::weighNode($child);
        }

        return $weight;
    }

    /**
     * Return the estimated bytes a decoded literal value retains.
     */
    private static function weighLiteral(mixed $value): int
    {
        $weight = self::LITERAL_VALUE_WEIGHT;

        if (is_string($value)) {
            return $weight + strlen($value);
        }

        if (is_array($value) || $value instanceof stdClass) {
            // @phpstan-ignore foreach.nonIterable (PHP iterates the public properties of stdClass)
            foreach ($value as $key => $element) {
                $weight += (is_string($key) ? strlen($key) : 0) + self::weighLiteral($element);
            }
        }

        return $weight;
    }

    /**
     * Determine whether a decoded literal contains a map with integer keys.
     */
    public static function hasIntegerKeyedMap(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        if (! array_is_list($value)) {
            foreach ($value as $key => $_) {
                if (is_int($key)) {
                    return true;
                }
            }
        }

        foreach ($value as $element) {
            if (self::hasIntegerKeyedMap($element)) {
                return true;
            }
        }

        return false;
    }
}
